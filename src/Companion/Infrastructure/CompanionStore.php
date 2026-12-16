<?php

declare(strict_types=1);

namespace Companion\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Realtime\Application\PresenceInterface;
use Realtime\Application\SignalInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use Realtime\Domain\SignalKind;
use Realtime\Domain\Subject;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Portia on the person's computer: pairings, computers and the actions the Chat sends them.
 *
 * Plain SQL rather than entities: the computer's long poll and the Chat's wait both read rows another process
 * just wrote, and an entity manager would hand back its own stale copy. Each statement is committed as it runs: no
 * caller holds a transaction around this store, which is what lets the doorbell ring right after an insert. Should one
 * ever do so, the ring may come before the commit: a warning says so in the log.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the module's one way to its tables, its doorbell and its log
 */
final class CompanionStore
{
    /**
     * A computer that has not asked for work for this long is not offered to the Chat, unless it listens on the event
     * server: such a computer asks only when it is rung.
     */
    public const ONLINE_SECONDS = 90;

    /** How long the computer waits for an answer in Portia before refusing. */
    public const APPROVAL_SECONDS = 120;

    /** How long a command's « for this conversation » answer lasts on the computer (the app's GRANT_MS). */
    public const GRANT_SECONDS = 3600;

    /** What the computer says of a refusal (the app's MSG_REFUSED), said for it when it cannot read one. */
    public const REFUSED_IN_PORTIA = 'La personne a refusé dans Portia.';

    /** The kinds of action the person approves in Portia before the computer does them. */
    public const GATED = ['write_file', 'run_command', 'add_folder'];

    /** What nobody collected in this long is no longer awaited by any Chat. */
    public const PENDING_SECONDS = 300;

    /**
     * What the computer took and did not finish in this long is given up: the approval's two minutes plus a command's
     * own two minutes, with room to spare.
     */
    public const CLAIMED_SECONDS = 420;

    /**
     * Past the approval's two minutes, a computer that is no longer there will not answer: the action ends as « the
     * connection was cut » instead of waiting CLAIMED_SECONDS (Sana, 16/12). The margin leaves the app time to send
     * its own « nobody answered ». A command may still run its own two minutes after the approval, so it gets them.
     */
    public const CUT_GRACE_SECONDS = 15;

    /** The error stored on an action ended because its computer was gone; the Chat tells the model so. */
    public const CONNECTION_LOST = 'connection_lost';

    /** The most actions one expiry pass gives up, so a pass stays short whatever was left behind. */
    public const EXPIRE_BATCH = 200;

    /** What stopWaiting() made of an action: dropped before the computer took it, left to the computer, or finished. */
    public const STOP_DROPPED = 'dropped';
    public const STOP_TAKEN = 'taken';
    public const STOP_FINISHED = 'finished';

    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const PAIRING_MINUTES = 10;

    public function __construct(
        private Connection $db,
        private SignalInterface $signal,
        private PresenceInterface $presence,
        private LoggerInterface $logger,
    ) {
    }

    /** @return array{id:string,code:string,secret:string,expires_in:int} */
    public function createPairing(string $name, string $platform, string $version): array
    {
        $this->db->executeStatement('DELETE FROM companion_pairing WHERE expires_at < ?', [self::now(-3600)]);

        $id = Uuid::uuid4();
        $secret = bin2hex(random_bytes(24));
        $code = self::code();
        $this->db->insert('companion_pairing', [
            'id' => $id->getBytes(),
            'code' => $code,
            'secret_hash' => hash('sha256', $secret),
            'name' => self::clip($name, 80, 'Ordinateur'),
            'platform' => self::clip($platform, 16, 'windows'),
            'version' => self::clip($version, 32, '0'),
            'status' => 'pending',
            'user_id' => null,
            'created_at' => self::now(),
            'expires_at' => self::now(self::PAIRING_MINUTES * 60),
        ], ['id' => ParameterType::BINARY]);

        return ['id' => $id->toString(), 'code' => $code, 'secret' => $secret, 'expires_in' => self::PAIRING_MINUTES * 60];
    }

    /** A pairing still waiting for its code to be confirmed, for the page that confirms it. */
    public function pendingPairing(string $code): ?array
    {
        $row = $this->db->fetchAssociative(
            "SELECT name, platform, code FROM companion_pairing WHERE code = ? AND status = 'pending' AND expires_at > ?",
            [self::normalizeCode($code), self::now()]
        );

        return $row === false ? null : $row;
    }

    /** The signed-in person says yes or no to a code; false when there is no such waiting code. */
    public function decidePairing(string $code, UserEntity $user, bool $approve): bool
    {
        return $this->db->executeStatement(
            "UPDATE companion_pairing SET status = ?, user_id = ? WHERE code = ? AND status = 'pending' AND expires_at > ?",
            [$approve ? 'approved' : 'refused', self::bytes($user), self::normalizeCode($code), self::now()],
            [ParameterType::STRING, ParameterType::BINARY]
        ) === 1;
    }

    /**
     * What the computer learns when it asks about its pairing. Once approved, the token is made and handed over
     * exactly once: the pairing is then spent.
     *
     * @return array{status:string,token?:string,device?:array{id:string,name:string},account?:array{name:string}}
     */
    public function claimPairing(string $id, string $secret): array
    {
        if (!Uuid::isValid($id)) {
            return ['status' => 'expired'];
        }
        $row = $this->db->fetchAssociative(
            'SELECT * FROM companion_pairing WHERE id = ?',
            [Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY]
        );
        if ($row === false || !hash_equals((string) $row['secret_hash'], hash('sha256', $secret))) {
            return ['status' => 'expired'];
        }
        if ($row['status'] === 'refused') {
            return ['status' => 'refused'];
        }
        if ($row['status'] !== 'approved') {
            return ['status' => $row['expires_at'] > self::now() && $row['status'] === 'pending' ? 'pending' : 'expired'];
        }

        // Spend the pairing first: two polls racing must not both get a token.
        $spent = $this->db->executeStatement(
            "UPDATE companion_pairing SET status = 'claimed' WHERE id = ? AND status = 'approved'",
            [$row['id']],
            [ParameterType::BINARY]
        );
        if ($spent !== 1) {
            return ['status' => 'expired'];
        }

        $token = 'pc_' . bin2hex(random_bytes(32));
        $device = Uuid::uuid4();
        $this->db->insert('companion_device', [
            'id' => $device->getBytes(),
            'user_id' => $row['user_id'],
            'name' => $row['name'],
            'platform' => $row['platform'],
            'version' => $row['version'],
            'token_hash' => hash('sha256', $token),
            'folders' => '[]',
            'created_at' => self::now(),
            'last_seen_at' => self::now(),
        ], ['id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);

        return [
            'status' => 'approved',
            'token' => $token,
            'device' => ['id' => $device->toString(), 'name' => (string) $row['name']],
            'account' => ['name' => $this->accountName($row['user_id'])],
        ];
    }

    /** The computer a token belongs to, with its owner's id as bytes; null when unknown or unlinked. */
    public function deviceByToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT d.*, u.status AS user_status FROM companion_device d JOIN user u ON u.id = d.user_id WHERE d.token_hash = ?',
            [hash('sha256', $token)]
        );
        if ($row === false || (int) $row['user_status'] !== 1) {
            return null;
        }
        $this->db->executeStatement('UPDATE companion_device SET last_seen_at = ? WHERE id = ?', [self::now(), $row['id']], [ParameterType::STRING, ParameterType::BINARY]);

        return $row;
    }

    /**
     * The id of the computer a token belongs to, for the event server; null when unknown, unlinked or its owner is no
     * longer active. Reads only: listening is not asking for work, so the computer is not marked as seen.
     */
    public function linkedDeviceId(string $token): ?string
    {
        if ($token === '') {
            return null;
        }
        $deviceId = $this->db->fetchOne(
            'SELECT d.id FROM companion_device d JOIN user u ON u.id = d.user_id'
            . ' WHERE d.token_hash = ? AND u.status = 1',
            [hash('sha256', $token)]
        );

        return is_string($deviceId) ? Uuid::fromBytes($deviceId)->toString() : null;
    }

    /**
     * Whether this computer is still linked to an active person.
     *
     * @SuppressWarnings(PHPMD.StaticAccess) a Uuid is only made through its static constructors
     */
    public function isLinked(string $deviceId): bool
    {
        if (!Uuid::isValid($deviceId)) {
            return false;
        }

        return $this->db->fetchOne(
            'SELECT 1 FROM companion_device d JOIN user u ON u.id = d.user_id WHERE d.id = ? AND u.status = 1',
            [Uuid::fromString($deviceId)->getBytes()],
            [ParameterType::BINARY]
        ) !== false;
    }

    /**
     * @param list<array{path:string,label:string}> $folders
     * @param list<array{path:string,label:string}> $rules
     */
    public function hello(array $device, string $name, string $version, array $folders, array $rules = [], array $places = []): void
    {
        $stored = json_encode(['folders' => $folders, 'rules' => $rules, 'places' => $places], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->executeStatement(
            'UPDATE companion_device SET name = ?, version = ?, folders = ? WHERE id = ?',
            [self::clip($name, 80, (string) $device['name']), self::clip($version, 32, (string) $device['version']), $stored, $device['id']],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY]
        );
    }

    public function accountName(string $userBytes): string
    {
        $row = $this->db->fetchAssociative('SELECT first_name, last_name, email FROM user WHERE id = ?', [$userBytes], [ParameterType::BINARY]);
        if ($row === false) {
            return '';
        }
        $name = trim($row['first_name'] . ' ' . mb_substr((string) $row['last_name'], 0, 1) . ($row['last_name'] ? '.' : ''));

        return $name !== '' ? $name : (string) $row['email'];
    }

    /** @return list<array{id:string,name:string,platform:string,version:string,folders:list<array{path:string,label:string}>,created_at:string,last_seen_at:?string,online:bool}> */
    public function devicesOf(UserEntity $user): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM companion_device WHERE user_id = ? ORDER BY created_at DESC',
            [self::bytes($user)],
            [ParameterType::BINARY]
        );

        // Where each folder is filed (24/11: the folders live in the projects now), shown beside it on « My computers ».
        $filed = $this->db->fetchAllAssociative(
            'SELECT p.device_id, p.path, w.id AS project_id, w.name AS project_name FROM companion_project_folder p'
            . ' JOIN work_folder w ON w.id = p.work_folder_id WHERE p.user_id = ? ORDER BY w.name ASC',
            [self::bytes($user)],
            [ParameterType::BINARY]
        );

        return array_map(function (array $row) use ($filed): array {
            $device = $this->present($row);
            foreach ($device['folders'] as $i => $folder) {
                $device['folders'][$i]['projects'] = [];
                foreach ($filed as $f) {
                    if ($f['device_id'] === $row['id'] && self::covers(['folders' => json_encode([$folder])], (string) $f['path'])) {
                        $device['folders'][$i]['projects'][] = ['id' => Uuid::fromBytes($f['project_id'])->toString(), 'name' => (string) $f['project_name']];
                    }
                }
            }

            return $device;
        }, $rows);
    }

    /**
     * The computer the Chat may use for this person: the one that asked for work most recently, if it is online. The
     * event server is asked only when no computer asked lately.
     */
    public function onlineDeviceOf(UserEntity $user): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM companion_device WHERE user_id = ? AND last_seen_at > ? ORDER BY last_seen_at DESC',
            [self::bytes($user), self::now(-self::ONLINE_SECONDS)],
            [ParameterType::BINARY]
        );
        if ($row !== false) {
            return $row;
        }

        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM companion_device WHERE user_id = ? ORDER BY last_seen_at DESC',
            [self::bytes($user)],
            [ParameterType::BINARY]
        );
        foreach ($rows as $row) {
            if ($this->presence->isPresent(self::channel($row['id']))) {
                return $row;
            }
        }

        return null;
    }

    public function deviceOf(UserEntity $user, string $deviceId): ?array
    {
        if (!Uuid::isValid($deviceId)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT * FROM companion_device WHERE id = ? AND user_id = ?',
            [Uuid::fromString($deviceId)->getBytes(), self::bytes($user)],
            [ParameterType::BINARY, ParameterType::BINARY]
        );

        return $row === false ? null : $row;
    }

    /**
     * Unlinking forgets the computer: its token stops working and its waiting actions go with it. A computer that
     * listens on the event server is cut off once it is gone, and told not to come back with that token.
     */
    public function forget(string $deviceBytes): void
    {
        $this->db->executeStatement('DELETE FROM companion_action WHERE device_id = ?', [$deviceBytes], [ParameterType::BINARY]);
        $this->db->executeStatement('DELETE FROM companion_device WHERE id = ?', [$deviceBytes], [ParameterType::BINARY]);
        $device = self::channel($deviceBytes);
        $this->signal->disconnect(new Subject($device->namespace->value, $device->identifier));
    }

    /**
     * @param array<string,mixed> $params
     * @param null|string $messageId the Chat's message parked on this action, when the turn waits for it
     * @param null|string $callId the call of that message the action answers
     */
    public function enqueue(
        array $device,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $title,
        string $kind,
        array $params,
        ?string $conversationId = null,
        ?string $messageId = null,
        ?string $callId = null,
    ): string {
        $id = Uuid::uuid4();
        $this->db->insert('companion_action', [
            'id' => $id->getBytes(),
            'device_id' => $device['id'],
            'workspace_id' => $workspace->getId()->getValue()->getBytes(),
            'user_id' => self::bytes($user),
            'conversation_id' => $conversationId,
            'message_id' => $messageId,
            'call_id' => $callId === null ? null : mb_substr($callId, 0, 100),
            'conversation_title' => self::clip($title, 255, 'Chat'),
            'kind' => $kind,
            'params' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'pending',
            'created_at' => self::now(),
        ], ['id' => ParameterType::BINARY, 'device_id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);

        // Not held until the request ends: the Chat and « My computers » wait for the answer inside this very request.
        // The insert above is already committed, so the computer finds the action when it comes to read.
        $this->ring($device['id']);

        return $id->toString();
    }

    /**
     * The oldest action waiting for this computer, now marked as taken; null when there is none. Taking one that
     * needs an approval rings its person: their Chat shows the card.
     */
    public function claimNext(array $device): ?array
    {
        $this->expireStale($device['id']);
        $row = $this->db->fetchAssociative(
            "SELECT * FROM companion_action WHERE device_id = ? AND status = 'pending' ORDER BY created_at ASC",
            [$device['id']],
            [ParameterType::BINARY]
        );
        if ($row === false) {
            return null;
        }
        $taken = $this->db->executeStatement(
            "UPDATE companion_action SET status = 'claimed', claimed_at = ? WHERE id = ? AND status = 'pending'",
            [self::now(), $row['id']],
            [ParameterType::STRING, ParameterType::BINARY]
        );
        if ($taken !== 1) {
            return null;
        }
        if (in_array($row['kind'], self::GATED, true)) {
            $this->ringPerson((string) $row['user_id']);
        }

        return $row;
    }

    /**
     * The computer hands back a result, once. A Chat turn parked on it, or a card waiting for it, learns it from the
     * ring on its person's channel, sent once the result is stored.
     *
     * @param array<string,mixed>|null $output
     */
    public function finish(array $device, string $actionId, string $status, ?array $output, ?string $error): bool
    {
        if (!Uuid::isValid($actionId) || !in_array($status, ['done', 'refused', 'failed'], true)) {
            return false;
        }
        $result = json_encode(['output' => $output, 'error' => $error], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $id = Uuid::fromString($actionId)->getBytes();

        $finished = $this->db->executeStatement(
            "UPDATE companion_action SET status = ?, result = ?, finished_at = ? WHERE id = ? AND device_id = ? AND status = 'claimed'",
            [$status, $result, self::now(), $id, $device['id']],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY]
        ) === 1;
        if ($finished) {
            $row = $this->db->fetchAssociative('SELECT user_id, kind, message_id FROM companion_action WHERE id = ?', [$id], [ParameterType::BINARY]);
            if ($row !== false && (self::followed($row) || in_array($row['kind'], self::GATED, true))) {
                $this->ringPerson((string) $row['user_id']);
            }
        }

        return $finished;
    }

    /**
     * Gives up the actions nobody finished: waiting for the computer longer than PENDING_SECONDS, or taken by it longer
     * than CLAIMED_SECONDS ago. Each is changed only if it is still in the state it was read in, so two passes at once
     * give up each action once; whoever follows one (a parked Chat turn, a page importing a file) is rung awake. At
     * most EXPIRE_BATCH per pass.
     *
     * @param null|string $deviceBytes only this computer's actions
     * @param null|string $messageId only the action this Chat message is parked on
     * @return int how many were given up
     */
    public function expireStale(?string $deviceBytes = null, ?string $messageId = null): int
    {
        $sql = 'SELECT id, user_id, message_id, kind, status FROM companion_action'
            . " WHERE ((status = 'pending' AND created_at < ?) OR (status = 'claimed' AND COALESCE(claimed_at, created_at) < ?))";
        $params = [self::now(-self::PENDING_SECONDS), self::now(-self::CLAIMED_SECONDS)];
        $types = [ParameterType::STRING, ParameterType::STRING];
        if ($deviceBytes !== null) {
            $sql .= ' AND device_id = ?';
            $params[] = $deviceBytes;
            $types[] = ParameterType::BINARY;
        }
        if ($messageId !== null) {
            $sql .= ' AND message_id = ?';
            $params[] = $messageId;
            $types[] = ParameterType::STRING;
        }
        $rows = $this->db->fetchAllAssociative($sql . ' ORDER BY created_at ASC LIMIT ' . self::EXPIRE_BATCH, $params, $types);

        $expired = $this->endCutOff($deviceBytes, $messageId);
        foreach ($rows as $row) {
            $changed = $this->db->executeStatement(
                "UPDATE companion_action SET status = 'expired', finished_at = ? WHERE id = ? AND status = ?",
                [self::now(), $row['id'], $row['status']],
                [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING]
            );
            if ($changed !== 1) {
                continue;
            }
            $expired++;
            if (self::followed($row)) {
                $this->ringPerson((string) $row['user_id']);
            }
        }

        return $expired;
    }

    /**
     * Whether someone waits for this action to end and is rung when it does: a Chat turn parked on it, or the project
     * page that asked for a file (PR 3). A card waiting for an approval is rung by finish() alone.
     *
     * @param array<string,mixed> $row
     */
    private static function followed(array $row): bool
    {
        return $row['message_id'] !== null || $row['kind'] === 'import_file';
    }

    /**
     * Ends the actions taken by a computer that went away: past the approval's two minutes (a command: plus its own
     * two minutes) and no longer online, it will not answer. Same guard as expireStale(): changed only while still
     * claimed, and a parked turn is rung awake.
     *
     * @param null|string $deviceBytes only this computer's actions
     * @param null|string $messageId only the action this Chat message is parked on
     */
    private function endCutOff(?string $deviceBytes, ?string $messageId): int
    {
        $sql = 'SELECT a.id, a.user_id, a.message_id, a.kind, a.device_id, d.last_seen_at FROM companion_action a'
            . ' JOIN companion_device d ON d.id = a.device_id'
            . " WHERE a.status = 'claimed' AND ("
            . "(a.kind <> 'run_command' AND COALESCE(a.claimed_at, a.created_at) < ?)"
            . " OR (a.kind = 'run_command' AND COALESCE(a.claimed_at, a.created_at) < ?))"
            // Only computers not seen lately count toward the batch; whether they listen is asked below.
            . ' AND (d.last_seen_at IS NULL OR d.last_seen_at <= ?)'
            // A file being sent (PR 3) is the computer at work, whatever the event server says: only the 7 minutes end it.
            . " AND NOT (a.kind = 'import_file' AND a.result IS NOT NULL)";
        $params = [
            self::now(-(self::APPROVAL_SECONDS + self::CUT_GRACE_SECONDS)),
            self::now(-(2 * self::APPROVAL_SECONDS + self::CUT_GRACE_SECONDS)),
            self::now(-self::ONLINE_SECONDS),
        ];
        $types = [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING];
        if ($deviceBytes !== null) {
            $sql .= ' AND a.device_id = ?';
            $params[] = $deviceBytes;
            $types[] = ParameterType::BINARY;
        }
        if ($messageId !== null) {
            $sql .= ' AND a.message_id = ?';
            $params[] = $messageId;
            $types[] = ParameterType::STRING;
        }
        $rows = $this->db->fetchAllAssociative($sql . ' ORDER BY a.created_at ASC LIMIT ' . self::EXPIRE_BATCH, $params, $types);

        $online = [];
        $ended = 0;
        foreach ($rows as $row) {
            $online[$row['device_id']] ??= $this->isOnline($row);
            if ($online[$row['device_id']]) {
                continue;
            }
            $changed = $this->db->executeStatement(
                "UPDATE companion_action SET status = 'expired', result = ?, finished_at = ? WHERE id = ? AND status = 'claimed'",
                [json_encode(['output' => null, 'error' => self::CONNECTION_LOST]), self::now(), $row['id']],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY]
            );
            if ($changed !== 1) {
                continue;
            }
            $ended++;
            if (self::followed($row)) {
                $this->ringPerson((string) $row['user_id']);
            }
        }

        return $ended;
    }

    /**
     * Where the action a Chat message is parked on stands, for that person in that workspace; null when there is none.
     * An action nobody finished in time is given up first, so a page that reads it never waits on it forever.
     *
     * @return null|array{id:string,kind:string,status:string,decision:?string}
     */
    public function actionOfMessage(UserEntity $user, WorkspaceEntity $workspace, string $messageId): ?array
    {
        if (!Uuid::isValid($messageId)) {
            return null;
        }
        $this->expireStale(null, $messageId);
        $row = $this->db->fetchAssociative(
            'SELECT id, kind, status, decision FROM companion_action WHERE message_id = ? AND user_id = ? AND workspace_id = ?'
            . ' ORDER BY created_at DESC',
            [$messageId, self::bytes($user), $workspace->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY]
        );

        return $row === false ? null : [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'kind' => (string) $row['kind'],
            'status' => (string) $row['status'],
            'decision' => is_string($row['decision']) ? $row['decision'] : null,
        ];
    }

    /**
     * The action a parked call of a Chat message waits for, as stored: whoever reads it checks it belongs to the
     * conversation and workspace in hand.
     *
     * @return null|array{id:string,workspace_id:string,conversation_id:?string,status:string,decision:?string,output:?array,error:?string,taken:bool}
     */
    public function actionForCall(string $messageId, string $callId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT id, workspace_id, conversation_id, status, decision, result, claimed_at FROM companion_action'
            . ' WHERE message_id = ? AND call_id = ? ORDER BY created_at DESC',
            [$messageId, mb_substr($callId, 0, 100)]
        );
        if ($row === false) {
            return null;
        }
        $result = is_string($row['result']) ? json_decode($row['result'], true) : null;

        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'workspace_id' => Uuid::fromBytes($row['workspace_id'])->toString(),
            'conversation_id' => is_string($row['conversation_id']) ? $row['conversation_id'] : null,
            'status' => (string) $row['status'],
            'decision' => is_string($row['decision']) ? $row['decision'] : null,
            'output' => is_array($result['output'] ?? null) ? $result['output'] : null,
            'error' => is_string($result['error'] ?? null) ? $result['error'] : null,
            'taken' => self::taken($row),
        ];
    }

    /**
     * The person stopped waiting in the Chat, or the turn moved on without this action.
     *
     * What the computer had not taken yet is dropped (STOP_DROPPED). What it took stays taken, so its result still
     * lands (review of 14/12: a write covered by one of the person's rules runs without any decision, and dropping it
     * made the Chat say it was not done while the computer did it); an approval it still waits for is refused, so
     * nothing is allowed after the turn moved on (STOP_TAKEN). A refused one is dropped like one not taken. Nothing
     * changes once the computer finished (STOP_FINISHED). The computer is rung whenever something changed.
     *
     * @return self::STOP_* what became of the action
     */
    public function stopWaiting(string $actionId): string
    {
        if (!Uuid::isValid($actionId)) {
            return self::STOP_FINISHED;
        }
        $id = Uuid::fromString($actionId)->getBytes();
        $dropped = $this->db->executeStatement(
            "UPDATE companion_action SET status = 'expired', finished_at = ? WHERE id = ?"
            . " AND (status = 'pending' OR (status = 'claimed' AND decision = 'refused'))",
            [self::now(), $id],
            [ParameterType::STRING, ParameterType::BINARY]
        ) === 1;
        $refused = !$dropped && $this->db->executeStatement(
            "UPDATE companion_action SET decision = 'refused' WHERE id = ? AND status = 'claimed' AND decision IS NULL",
            [$id],
            [ParameterType::BINARY]
        ) === 1;
        if ($dropped || $refused) {
            $device = $this->db->fetchOne('SELECT device_id FROM companion_action WHERE id = ?', [$id], [ParameterType::BINARY]);
            if (is_string($device)) {
                $this->ring($device);
            }
        }
        if ($dropped) {
            return self::STOP_DROPPED;
        }
        $status = $this->db->fetchOne('SELECT status FROM companion_action WHERE id = ?', [$id], [ParameterType::BINARY]);

        return self::stoppedAs($status, $refused);
    }

    /**
     * What stopping made of an action the computer had taken: still taken, or given up by the cron right after it
     * was told no (review of 14/12), so it may still have run; otherwise finished.
     *
     * @return self::STOP_TAKEN|self::STOP_FINISHED
     */
    private static function stoppedAs(mixed $status, bool $refused): string
    {
        $takenThenExpired = $refused && $status === 'expired';

        return $status === 'claimed' || $takenThenExpired ? self::STOP_TAKEN : self::STOP_FINISHED;
    }

    /**
     * Whether this computer took another action it has not finished: it is busy with it, not gone. It takes its
     * actions one at a time, oldest first, so that one came before this.
     */
    public function busyWithAnother(array $device, string $actionId): bool
    {
        if (!Uuid::isValid($actionId)) {
            return false;
        }

        return $this->db->fetchOne(
            "SELECT 1 FROM companion_action WHERE device_id = ? AND status = 'claimed' AND id <> ?",
            [$device['id'], Uuid::fromString($actionId)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY]
        ) !== false;
    }

    /**
     * `taken`: the computer took the action and was not told no, so it may have done it whatever its status says now:
     * an action given up while taken (a laptop asleep in the middle of a command) may have run (Sana, 14/12).
     *
     * @return array{status:string,output:?array,error:?string,taken:bool}
     */
    public function outcome(string $actionId): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT status, result, claimed_at, decision FROM companion_action WHERE id = ?',
            [Uuid::fromString($actionId)->getBytes()],
            [ParameterType::BINARY]
        );
        if ($row === false) {
            return ['status' => 'expired', 'output' => null, 'error' => null, 'taken' => false];
        }
        $result = is_string($row['result']) ? json_decode($row['result'], true) : null;

        return [
            'status' => (string) $row['status'],
            'output' => is_array($result['output'] ?? null) ? $result['output'] : null,
            'error' => is_string($result['error'] ?? null) ? $result['error'] : null,
            'taken' => self::taken($row),
        ];
    }

    /**
     * Whether the computer took this action and was not told no: claimed_at is set when it takes it and never
     * cleared, `decision = refused` means it was told not to.
     *
     * @param array<string,mixed> $row
     */
    private static function taken(array $row): bool
    {
        return $row['claimed_at'] !== null && $row['decision'] !== 'refused';
    }

    /**
     * What waits for this person's approval right now, for the card in the Chat: actions the computer took but
     * has not finished that need an approval, at most five minutes old.
     *
     * Everything is approved in Portia since 24/11 (Yves: « le pilotage complet dans Portia »); the computer keeps
     * one guard of its own, the folders, which only a person picking on the computer can add.
     *
     * @return list<array{id:string,kind:string,summary:string,path:string,preview:string,command:string,asked_at:string,choices:list<string>}>
     */
    public function awaitingApproval(UserEntity $user): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, device_id, kind, params, conversation_id, created_at FROM companion_action WHERE user_id = ? AND status = 'claimed'"
            . " AND decision IS NULL AND kind IN ('write_file','run_command','add_folder') AND created_at > ? ORDER BY created_at ASC",
            [self::bytes($user), self::now(-300)],
            [ParameterType::BINARY]
        );
        // A folder the person clicked on « My computers » was approved by that click: no card for it.
        $rows = array_values(array_filter(
            $rows,
            fn (array $row): bool => (json_decode((string) $row['params'], true)['confirmed'] ?? false) !== true
        ));

        return array_map(function (array $row): array {
            $params = json_decode((string) $row['params'], true) ?: [];

            return [
                'id' => Uuid::fromBytes($row['id'])->toString(),
                'kind' => (string) $row['kind'],
                'summary' => (string) ($params['summary'] ?? ''),
                'path' => (string) ($params['path'] ?? $params['cwd'] ?? ''),
                'preview' => mb_substr((string) ($params['content'] ?? ''), 0, 2000),
                'command' => (string) ($params['command'] ?? ''),
                'asked_at' => (string) $row['created_at'],
                // Seconds left before the computer refuses on its own (it waits two minutes for an answer). Counted
                // here, on the server's clock, so the browser's clock and time zone never enter the countdown.
                'expires_in' => max(0, self::APPROVAL_SECONDS - (time() - (int) strtotime((string) $row['created_at']))),
                'device_id' => Uuid::fromBytes($row['device_id'])->toString(),
                'choices' => self::choices((string) $row['kind'], $row['conversation_id'] !== null),
            ];
        }, $rows);
    }

    /** The answers an approval can take: the third one depends on what is asked. */
    private static function choices(string $kind, bool $hasConversation): array
    {
        return match (true) {
            $kind === 'write_file' => ['approved', 'always_folder', 'refused'],
            $kind === 'run_command' && $hasConversation => ['approved', 'conversation_hour', 'refused'],
            default => ['approved', 'refused'],
        };
    }

    /** The person answers an approval in Portia; the computer reads it. False when not possible. */
    public function decide(UserEntity $user, string $actionId, string $decision): bool
    {
        if (!Uuid::isValid($actionId)) {
            return false;
        }
        $row = $this->db->fetchAssociative(
            'SELECT kind, conversation_id, device_id FROM companion_action'
            . " WHERE id = ? AND user_id = ? AND status = 'claimed' AND decision IS NULL",
            [Uuid::fromString($actionId)->getBytes(), self::bytes($user)],
            [ParameterType::BINARY, ParameterType::BINARY]
        );
        if ($row === false || !in_array($decision, self::choices((string) $row['kind'], $row['conversation_id'] !== null), true)) {
            return false;
        }

        $decided = $this->db->executeStatement(
            "UPDATE companion_action SET decision = ? WHERE id = ? AND user_id = ? AND status = 'claimed' AND decision IS NULL",
            [$decision, Uuid::fromString($actionId)->getBytes(), self::bytes($user)],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY]
        ) === 1;
        if ($decided) {
            if ($decision === 'refused') {
                $this->endUnreadRefusal(Uuid::fromString($actionId)->getBytes(), $row);
            }
            // The computer waits for this answer: it reads it when rung, as it reads its work (same reason as enqueue).
            $this->ring($row['device_id']);
            // The person's other screens fold the card, and a parked turn shows the action running.
            $this->ringPerson(self::bytes($user));
        }

        return $decided;
    }

    /**
     * A refusal the computer will not read: it went offline while it waited for this approval (closed, asleep). It
     * makes a change only once approved, so nothing ran: the action ends refused now, and a turn parked on it resumes
     * at once instead of waiting CLAIMED_SECONDS for the cron (Sana, 15/12).
     *
     * Not when the change may have run without an approval -- a write on a computer that keeps folder rules, a
     * command in a conversation given an hour -- since the card shows those too: they still wait for the computer or
     * the cron, which says they may have run.
     *
     * @param array<string,mixed> $row the action: kind, conversation_id, device_id
     */
    private function endUnreadRefusal(string $actionId, array $row): void
    {
        $device = $this->db->fetchAssociative(
            'SELECT * FROM companion_device WHERE id = ?',
            [$row['device_id']],
            [ParameterType::BINARY]
        );
        if ($device === false || $this->isOnline($device) || $this->mayRunUnapproved($row, $device)) {
            return;
        }

        $this->db->executeStatement(
            "UPDATE companion_action SET status = 'refused', result = ?, finished_at = ? WHERE id = ? AND status = 'claimed'"
            . " AND decision = 'refused'",
            [json_encode(['output' => null, 'error' => self::REFUSED_IN_PORTIA], JSON_UNESCAPED_UNICODE), self::now(), $actionId],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY]
        );
    }

    /**
     * Whether the computer may run this change without an approval: a write when it keeps folder rules (as it last
     * reported them, or as given since in Portia), a command when its conversation was given an hour.
     *
     * @param array<string,mixed> $row the action
     * @param array<string,mixed> $device its computer
     */
    private function mayRunUnapproved(array $row, array $device): bool
    {
        if ($row['kind'] === 'write_file') {
            return self::rules($device) !== [] || $this->db->fetchOne(
                "SELECT 1 FROM companion_action WHERE device_id = ? AND decision = 'always_folder'",
                [$device['id']],
                [ParameterType::BINARY]
            ) !== false;
        }
        if ($row['kind'] === 'run_command' && $row['conversation_id'] !== null) {
            // The hour runs from the answer, given at most APPROVAL_SECONDS after the computer took the action.
            return $this->db->fetchOne(
                "SELECT 1 FROM companion_action WHERE device_id = ? AND conversation_id = ? AND decision = 'conversation_hour'"
                . ' AND COALESCE(claimed_at, created_at) > ?',
                [$device['id'], $row['conversation_id'], self::now(-(self::GRANT_SECONDS + self::APPROVAL_SECONDS))],
                [ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING]
            ) !== false;
        }

        return false;
    }

    /**
     * Portia asks the computer for something the person just did on « My computers »: browse its folders, add the
     * folder they clicked, drop a folder or a rule, undo a write, show a file. The computer refuses system folders
     * on its own, whatever is asked (Yves, 24/11: folders are chosen in Portia, not in a Windows window).
     *
     * @param array<string,mixed> $params
     */
    public function request(array $device, WorkspaceEntity $workspace, UserEntity $user, string $kind, array $params): ?string
    {
        if (!in_array($kind, self::REQUESTS, true)) {
            return null;
        }
        if ($kind === 'add_folder') {
            // Clicked by the person on the page: that click is the approval.
            $params = ['path' => (string) ($params['path'] ?? ''), 'confirmed' => true];
        }

        return $this->enqueue($device, $workspace, $user, 'Portia', $kind, $params);
    }

    public const REQUESTS = ['pick_folder', 'browse', 'add_folder', 'list_folder', 'remove_folder', 'remove_rule', 'undo', 'reveal'];

    /**
     * Portia asks the computer for a file of a folder this person filed in a project, to import it there: the click
     * on « Importer » is the approval, as for add_folder. Only a file inside that filed folder, on its own computer, can
     * be asked; the computer still refuses on its own whatever lies outside its authorized folders. Whether the person
     * may add to the project is the caller's to check.
     *
     * @param array{target:string,max_bytes:int} $import where the file goes (document, images, videos) and its cap
     * @return array{id:string}|string the action, or why it cannot be asked: `not_found` (no such filed folder of this
     *   person in this project) or `outside` (the path is not a file inside it)
     */
    public function requestImport(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $workFolderId,
        string $localFolderId,
        string $path,
        array $import,
    ): array|string {
        if (!Uuid::isValid($workFolderId) || !Uuid::isValid($localFolderId)) {
            return 'not_found';
        }
        $filed = $this->db->fetchAssociative(
            'SELECT p.path, p.device_id FROM companion_project_folder p JOIN companion_device d ON d.id = p.device_id'
            . ' WHERE p.id = ? AND p.work_folder_id = ? AND p.user_id = ? AND d.user_id = ?',
            [Uuid::fromString($localFolderId)->getBytes(), Uuid::fromString($workFolderId)->getBytes(), self::bytes($user), self::bytes($user)],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY]
        );
        if ($filed === false) {
            return 'not_found';
        }
        $root = (string) $filed['path'];
        $path = trim($path);
        $segments = preg_split('/[\\\\\/]/', $path) ?: [];
        $name = (string) end($segments);
        if (
            in_array('..', $segments, true) || in_array('.', $segments, true) || $name === ''
            || !self::covers(['folders' => json_encode([['path' => $root, 'label' => '']])], $path)
            || strcasecmp(rtrim(str_replace('/', '\\', $path), '\\'), rtrim(str_replace('/', '\\', $root), '\\')) === 0
        ) {
            return 'outside';
        }

        return ['id' => $this->enqueue(['id' => $filed['device_id']], $workspace, $user, 'Portia', 'import_file', [
            'path' => $path,
            'name' => $name,
            'work_folder_id' => strtolower($workFolderId),
            'target' => $import['target'],
            'max_bytes' => $import['max_bytes'],
        ])];
    }

    /**
     * The computer starts sending the file of an import it took: the action must be this computer's, taken, an import,
     * of a file of that name (null: no file arrived, the name is not checked), and not sent yet. It is marked as being
     * sent in the same statement, so a second sending finds it taken, and no cut-off pass ends it while it is sent.
     *
     * @return array{params:array<string,mixed>,user_id:string,workspace_id:string}|string the action, or why the file is
     *   not wanted: `not_found` (not this computer's import), `not_waiting` (finished, given up or already sent) or
     *   `wrong_name` (another file than the one asked)
     */
    public function takeImport(array $device, string $actionId, ?string $fileName): array|string
    {
        if (!Uuid::isValid($actionId)) {
            return 'not_found';
        }
        $id = Uuid::fromString($actionId)->getBytes();
        $row = $this->db->fetchAssociative(
            "SELECT params, user_id, workspace_id FROM companion_action WHERE id = ? AND device_id = ? AND kind = 'import_file'",
            [$id, $device['id']],
            [ParameterType::BINARY, ParameterType::BINARY]
        );
        if ($row === false) {
            return 'not_found';
        }
        $params = json_decode((string) $row['params'], true) ?: [];
        if ($fileName !== null && strcasecmp((string) ($params['name'] ?? ''), $fileName) !== 0) {
            return 'wrong_name';
        }
        $taken = $this->db->executeStatement(
            "UPDATE companion_action SET result = ? WHERE id = ? AND status = 'claimed' AND result IS NULL",
            [json_encode(['output' => null, 'error' => null, 'sending' => true]), $id],
            [ParameterType::STRING, ParameterType::BINARY]
        );

        return $taken === 1
            ? ['params' => $params, 'user_id' => (string) $row['user_id'], 'workspace_id' => (string) $row['workspace_id']]
            : 'not_waiting';
    }

    /** What came back from an action this person asked for; null when it is not theirs. */
    public function outcomeFor(UserEntity $user, string $actionId): ?array
    {
        if (!Uuid::isValid($actionId)) {
            return null;
        }
        $mine = $this->db->fetchOne(
            'SELECT 1 FROM companion_action WHERE id = ? AND user_id = ?',
            [Uuid::fromString($actionId)->getBytes(), self::bytes($user)],
            [ParameterType::BINARY, ParameterType::BINARY]
        );

        return $mine === false ? null : $this->outcome($actionId);
    }

    /**
     * What the Chat did on this computer lately, for « My computers ».
     *
     * @return list<array{id:string,kind:string,summary:string,path:string,status:string,error:?string,created_at:string,undoable:bool}>
     */
    public function activity(array $device, int $limit = 20): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, kind, params, status, result, created_at FROM companion_action WHERE device_id = ?"
            . " AND kind IN ('list_folder','read_file','write_file','run_command','add_folder') AND conversation_title <> 'Portia' ORDER BY created_at DESC LIMIT " . max(1, $limit),
            [$device['id']],
            [ParameterType::BINARY]
        );
        $undone = $this->db->fetchFirstColumn(
            "SELECT params FROM companion_action WHERE device_id = ? AND kind = 'undo' AND status = 'done'",
            [$device['id']],
            [ParameterType::BINARY]
        );
        $undone = array_filter(array_map(fn ($p) => json_decode((string) $p, true)['action_id'] ?? null, $undone));

        return array_map(function (array $row) use ($undone): array {
            $params = json_decode((string) $row['params'], true) ?: [];
            $result = is_string($row['result']) ? json_decode($row['result'], true) : null;
            $id = Uuid::fromBytes($row['id'])->toString();

            return [
                'id' => $id,
                'kind' => (string) $row['kind'],
                'summary' => (string) ($params['summary'] ?? ''),
                'path' => (string) ($params['path'] ?? $params['cwd'] ?? ''),
                'status' => in_array($id, $undone, true) ? 'undone' : (string) $row['status'],
                'error' => is_string($result['error'] ?? null) ? $result['error'] : null,
                'created_at' => (string) $row['created_at'],
                'undoable' => $row['kind'] === 'write_file' && $row['status'] === 'done' && !in_array($id, $undone, true),
            ];
        }, $rows);
    }

    /** The decision given in Portia on this computer's action, if any. */
    public function decisionFor(array $device, string $actionId): ?string
    {
        if (!Uuid::isValid($actionId)) {
            return null;
        }
        $decision = $this->db->fetchOne(
            'SELECT decision FROM companion_action WHERE id = ? AND device_id = ?',
            [Uuid::fromString($actionId)->getBytes(), $device['id']],
            [ParameterType::BINARY, ParameterType::BINARY]
        );

        return is_string($decision) ? $decision : null;
    }

    /**
     * The computer folders this person filed in a project (Yves, 24/11: « les dossiers de l'ordinateur deviennent des
     * dossiers de projet »). Personal: only their owner can reach that computer, so nobody else sees them.
     *
     * @return list<array{id:string,device_id:string,device_name:string,online:bool,path:string,label:string,available:bool}>
     */
    public function projectFolders(UserEntity $user, string $workFolderId): array
    {
        if (!Uuid::isValid($workFolderId)) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT p.id, p.path, p.label, d.id AS device_id, d.name AS device_name, d.folders, d.last_seen_at'
            . ' FROM companion_project_folder p JOIN companion_device d ON d.id = p.device_id'
            . ' WHERE p.work_folder_id = ? AND p.user_id = ? ORDER BY p.created_at ASC',
            [Uuid::fromString($workFolderId)->getBytes(), self::bytes($user)],
            [ParameterType::BINARY, ParameterType::BINARY]
        );

        $online = [];

        return array_map(function (array $row) use (&$online): array {
            // Several folders of one computer: the event server is asked once.
            $online[$row['device_id']] ??= $this->isOnline($row);

            return $this->presentProjectFolder($row, $online[$row['device_id']]);
        }, $rows);
    }

    /**
     * File a folder of one of this person's computers in a project. The folder must already be authorized on that
     * computer (or lie inside an authorized one): filing never widens what the computer lets Portia reach.
     *
     * @return array{folder:array,created:bool}|string the filed folder, or why it cannot be filed
     */
    public function fileInProject(UserEntity $user, string $workFolderId, string $deviceId, string $path): array|string
    {
        $device = $this->deviceOf($user, $deviceId);
        $path = rtrim(trim($path), '\\/');
        if ($device === null || !Uuid::isValid($workFolderId)) {
            return 'not_found';
        }
        if ($path === '' || !self::covers($device, $path)) {
            return 'not_authorized';
        }
        $folderBytes = Uuid::fromString($workFolderId)->getBytes();
        $existing = $this->db->fetchOne(
            'SELECT id FROM companion_project_folder WHERE work_folder_id = ? AND user_id = ? AND device_id = ? AND LOWER(path) = LOWER(?)',
            [$folderBytes, self::bytes($user), $device['id'], $path],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING]
        );
        if (is_string($existing)) {
            return ['folder' => $this->projectFolder($existing), 'created' => false];
        }
        $id = Uuid::uuid4();
        $segments = preg_split('/[\\\\\/]/', $path) ?: [];
        $this->db->insert('companion_project_folder', [
            'id' => $id->getBytes(),
            'work_folder_id' => $folderBytes,
            'device_id' => $device['id'],
            'user_id' => self::bytes($user),
            'path' => mb_substr($path, 0, 500),
            'label' => self::clip((string) end($segments), 80, $path),
            'created_at' => self::now(),
        ], ['id' => ParameterType::BINARY, 'work_folder_id' => ParameterType::BINARY, 'device_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);

        return ['folder' => $this->projectFolder($id->getBytes()), 'created' => true];
    }

    /** Take a folder out of a project; the computer keeps it authorized. */
    public function unfileFromProject(UserEntity $user, string $workFolderId, string $id): bool
    {
        if (!Uuid::isValid($workFolderId) || !Uuid::isValid($id)) {
            return false;
        }

        return $this->db->executeStatement(
            'DELETE FROM companion_project_folder WHERE id = ? AND work_folder_id = ? AND user_id = ?',
            [Uuid::fromString($id)->getBytes(), Uuid::fromString($workFolderId)->getBytes(), self::bytes($user)],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY]
        ) === 1;
    }

    private function projectFolder(string $idBytes): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT p.id, p.path, p.label, d.id AS device_id, d.name AS device_name, d.folders, d.last_seen_at'
            . ' FROM companion_project_folder p JOIN companion_device d ON d.id = p.device_id WHERE p.id = ?',
            [$idBytes],
            [ParameterType::BINARY]
        );

        $row = (array) $row;

        return $this->presentProjectFolder($row, $this->isOnline($row));
    }

    private function presentProjectFolder(array $row, bool $online): array
    {
        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'device_id' => Uuid::fromBytes($row['device_id'])->toString(),
            'device_name' => (string) $row['device_name'],
            'online' => $online,
            'path' => (string) $row['path'],
            'label' => (string) $row['label'],
            // Reachable now: the computer answers, and the folder is still authorized there.
            'available' => $online && self::covers(['folders' => $row['folders']], (string) $row['path']),
        ];
    }

    /** Whether a path is one of the computer's authorized folders, or lies inside one (Windows: case does not count). */
    public static function covers(array $device, string $path): bool
    {
        $path = strtolower(rtrim(str_replace('/', '\\', $path), '\\'));
        foreach (self::folders($device) as $folder) {
            $root = strtolower(rtrim(str_replace('/', '\\', $folder['path']), '\\'));
            if ($root !== '' && ($path === $root || str_starts_with($path, $root . '\\'))) {
                return true;
            }
        }

        return false;
    }

    /** The paths of the computer folders filed in a project, for the Chat of that project. */
    public function projectPaths(UserEntity $user, string $workFolderId, array $device): array
    {
        return array_values(array_filter(
            $this->projectFolders($user, $workFolderId),
            fn (array $f): bool => $f['device_id'] === Uuid::fromBytes($device['id'])->toString()
        ));
    }

    /** The Chat stopped waiting: whatever the computer had not started is dropped. */
    public function abandon(string $actionId): void
    {
        $this->db->executeStatement(
            "UPDATE companion_action SET status = 'expired', finished_at = ? WHERE id = ? AND status IN ('pending','claimed')",
            [self::now(), Uuid::fromString($actionId)->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY]
        );
    }

    /** @return list<array{path:string,label:string}> */
    public static function folders(array $device): array
    {
        $folders = is_string($device['folders'] ?? null) ? json_decode($device['folders'], true) : [];
        if (is_array($folders) && isset($folders['folders'])) {
            $folders = $folders['folders'];
        }

        return is_array($folders) ? array_values(array_filter($folders, fn ($f): bool => is_array($f) && is_string($f['path'] ?? null))) : [];
    }

    /**
     * The folders where writes go without asking, as the computer reported them. Kept beside the folders, in the
     * same column, so a hello from an older app (a plain list) still reads.
     *
     * @return list<array{path:string,label:string}>
     */
    public static function rules(array $device): array
    {
        return self::stored($device, 'rules');
    }

    /**
     * The person's known folders on the computer (Desktop, Documents, Downloads…), so the Chat can name a folder the
     * person speaks of, and the page can start its explorer there.
     *
     * @return list<array{path:string,label:string}>
     */
    public static function places(array $device): array
    {
        return self::stored($device, 'places');
    }

    /** @return list<array{path:string,label:string}> */
    private static function stored(array $device, string $key): array
    {
        $stored = is_string($device['folders'] ?? null) ? json_decode($device['folders'], true) : [];
        $list = is_array($stored) && isset($stored[$key]) && is_array($stored[$key]) ? $stored[$key] : [];

        return array_values(array_filter($list, fn ($r): bool => is_array($r) && is_string($r['path'] ?? null)));
    }

    public function present(array $row): array
    {
        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'name' => (string) $row['name'],
            'platform' => (string) $row['platform'],
            'version' => (string) $row['version'],
            'folders' => self::folders($row),
            'rules' => self::rules($row),
            'places' => self::places($row),
            'created_at' => (string) $row['created_at'],
            'last_seen_at' => $row['last_seen_at'] !== null ? (string) $row['last_seen_at'] : null,
            'online' => $this->isOnline($row),
        ];
    }

    /**
     * Online: it asked for work lately (the long poll of the older apps), or it listens on its channel of the event
     * server. The event server is not asked about a computer that asked lately.
     *
     * @param array<string,mixed> $row a computer, or a project folder's row that names its computer device_id
     */
    private function isOnline(array $row): bool
    {
        if ($row['last_seen_at'] !== null && $row['last_seen_at'] > self::now(-self::ONLINE_SECONDS)) {
            return true;
        }

        return $this->presence->isPresent(self::channel((string) ($row['device_id'] ?? $row['id'])));
    }

    /**
     * Tells the computer there is something for it to read. What it reads must already be committed: this store
     * commits each statement as it runs, so a transaction open here was opened by a caller, and the ring may then
     * come before the commit (the computer reads too early and finds nothing new until the next ring).
     */
    private function ring(string $deviceBytes): void
    {
        if ($this->db->isTransactionActive()) {
            $this->logger->warning('Computers: a computer is rung inside a transaction, before what it reads is committed.');
        }
        $this->signal->ring(self::channel($deviceBytes), SignalKind::Jobs);
    }

    /**
     * Tells the person's open pages that an action of theirs moved: a card to show or fold, a parked turn to resume.
     * Same rule as ring(): what they read is already committed.
     */
    private function ringPerson(string $userBytes): void
    {
        if ($this->db->isTransactionActive()) {
            $this->logger->warning('Computers: a person is rung inside a transaction, before what they read is committed.');
        }
        $this->signal->ring(new Channel(ChannelNamespace::User, Uuid::fromBytes($userBytes)->toString()), SignalKind::Jobs);
    }

    /** The computer's own channel on the event server. */
    private static function channel(string $deviceBytes): Channel
    {
        return new Channel(ChannelNamespace::Device, Uuid::fromBytes($deviceBytes)->toString());
    }

    public static function normalizeCode(string $code): string
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));

        return strlen($code) === 8 ? substr($code, 0, 4) . '-' . substr($code, 4) : $code;
    }

    private static function code(): string
    {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    private static function bytes(UserEntity $user): string
    {
        return $user->getId()->getValue()->getBytes();
    }

    private static function now(int $offsetSeconds = 0): string
    {
        return (new DateTimeImmutable())->modify(($offsetSeconds >= 0 ? '+' : '') . $offsetSeconds . ' seconds')->format('Y-m-d H:i:s');
    }

    private static function clip(string $value, int $length, string $fallback): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value));

        return $value === '' ? $fallback : mb_substr($value, 0, $length);
    }
}
