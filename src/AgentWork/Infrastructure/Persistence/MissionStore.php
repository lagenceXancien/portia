<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Persistence;

use AgentWork\Application\MissionTools;
use AgentWork\Domain\MissionException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ramsey\Uuid\Uuid;

/** Durable records use CAS revisions; no provider call belongs inside a DB transaction. */
final class MissionStore
{
    public function __construct(private Connection $db, private ?\Doctrine\ORM\EntityManagerInterface $em = null) {}

    public function transaction(callable $work): mixed { return $this->db->transactional(fn () => $work()); }

    /**
     * What a person does can meet the Agent's own progress at the same instant: the database then gives one of them
     * up, whole. It is done again, on the work as it now stands. $work writes nowhere but in these records.
     */
    public function gesture(callable $work): mixed
    {
        for ($attempt = 1; true; ++$attempt) {
            try {
                return $this->transaction($work);
            } catch (MissionException | RetryableException $met) {
                $isBusy = $met instanceof RetryableException || $met->reason === 'concurrent_update_retry';
                if (!$isBusy || $attempt === 4) {
                    throw $met;
                }
                usleep($attempt * 40000);
            }
        }
    }

    /**
     * Ajuste ce que les actions d'une mission tiennent engagé dans son plafond :
     * une action finie rend l'écart entre son estimation et son coût établi.
     */
    public function commit(string $missionId, float $delta): void
    {
        if ($delta == 0.0) { return; }
        $this->transaction(function () use ($missionId, $delta) {
            $mission = $this->get($missionId);
            $mission['payload']['tool_committed_credits'] = max(0.0, (float) ($mission['payload']['tool_committed_credits'] ?? 0) + $delta);
            $this->save($mission);
        });
    }

    public function archiveCorrections(array $mission, array $archive): void
    {
        if ($archive['kind'] !== 'accounting' || $archive['workspace_id'] !== $mission['workspace_id']) { throw new MissionException('invalid_accounting_archive'); }
        $this->db->executeStatement('UPDATE agent_work_record SET parent_id = ?, owner_id = ? WHERE parent_id = ? AND workspace_id = ? AND kind = ?',
            [$archive['id'], \AgentWork\Application\MissionAccountingArchive::OWNER, $mission['id'], $mission['workspace_id'], 'credit_correction']);
    }

    public function create(string $kind, string $workspace, string $owner, string $key, array $payload, ?string $parent = null, string $status = 'pending'): array
    {
        $dedup = hash('sha256', $key);
        $existing = $this->db->fetchAssociative('SELECT * FROM agent_work_record WHERE workspace_id = ? AND kind = ? AND dedup_key = ?', [$workspace, $kind, $dedup]);
        if ($existing) { return $this->decode($existing); }
        $row = ['id' => Uuid::uuid7()->toString(), 'workspace_id' => $workspace, 'owner_id' => $owner,
            'kind' => $kind, 'parent_id' => $parent, 'dedup_key' => $dedup, 'status' => $status,
            'revision' => 1, 'payload' => self::json($payload), 'created_at' => time(), 'updated_at' => time(),
            'next_at' => 0, 'lease_until' => 0, 'lease_token' => null];
        try { $this->db->insert('agent_work_record', $row); }
        catch (UniqueConstraintViolationException $error) {
            // An idempotent command can cross a second browser tab. Returning
            // its durable row makes a proposal launch a single mission even
            // when the two HTTP idempotency keys differ.
            $existing = $this->db->fetchAssociative('SELECT * FROM agent_work_record WHERE workspace_id = ? AND kind = ? AND dedup_key = ?', [$workspace, $kind, $dedup]);
            if ($existing) { return $this->decode($existing); }
            throw new MissionException('concurrent_request_retry');
        }
        return $this->decode($row);
    }

    public function get(string $id, ?string $workspace = null): array
    {
        $sql = 'SELECT * FROM agent_work_record WHERE id = ?';
        $params = [$id];
        if ($workspace !== null) { $sql .= ' AND workspace_id = ?'; $params[] = $workspace; }
        $row = $this->db->fetchAssociative($sql, $params);
        if (!$row) { throw new MissionException('mission_resource_not_found', 404); }
        return $this->decode($row);
    }
    public function byKey(string $kind, string $workspace, string $key): ?array
    {
        $r = $this->db->fetchAssociative('SELECT * FROM agent_work_record WHERE kind = ? AND workspace_id = ? AND dedup_key = ?', [$kind, $workspace, hash('sha256', $key)]);
        return $r ? $this->decode($r) : null;
    }
    public function consumeInbox(): void
    {
        foreach ($this->due('inbox', 100) as $event) {
            $session = $this->byKey('provider_session', 'provider', \AgentWork\Domain\Provider::resourceKey($event['payload']['provider'] ?? \AgentWork\Domain\Provider::OPENAI, (string) ($event['payload']['session_id'] ?? '')));
            if (!$session) {
                // Creation webhook can arrive before the local session mapping commits.
                if (time() - $event['created_at'] < 3600) { $event['next_at'] = time() + 60; }
                else { $event['status'] = 'unmatched'; }
            } else {
                $mission = $this->get($session['parent_id']);
                foreach ($this->list('run', $mission['workspace_id'], $mission['id']) as $run) {
                    if ($run['status'] === 'active') { $run['next_at'] = 0; $this->save($run); }
                }
                $event['status'] = 'done';
            }
            $this->save($event);
        }
    }

    public function save(array $row, ?string $event = null, array $eventPayload = []): array
    {
        return $this->transaction(function () use ($row, $event, $eventPayload) {
            // The mission cost is cumulative, including resumed attempts. Apply
            // only its delta in the same CAS transaction, never debit the wallet.
            if ($row['kind'] === 'mission' && isset($row['payload']['charged_credits'], $row['payload']['conversation_id'])) {
                $net = max(0, (float) $row['payload']['charged_credits'] - (float) ($row['payload']['refunded_credits'] ?? 0));
                $delta = $net - (float) ($row['payload']['conversation_cost_projected'] ?? 0);
                if ($delta != 0 && Uuid::isValid($row['payload']['conversation_id']) && Uuid::isValid($row['workspace_id'])) {
                    $changed = $this->db->executeStatement(
                        "UPDATE library_item SET used_credit_count = COALESCE(used_credit_count, 0) + ? WHERE id = ? AND workspace_id = ? AND discr = 'conversation'",
                        [$delta, Uuid::fromString($row['payload']['conversation_id'])->getBytes(), Uuid::fromString($row['workspace_id'])->getBytes()]);
                    if ($changed === 1) { $row['payload']['conversation_cost_projected'] = $net; }
                }
            }
            $updated = $this->db->executeStatement(
                'UPDATE agent_work_record SET payload = ?, status = ?, revision = revision + 1, updated_at = ?, next_at = ? WHERE id = ? AND revision = ?',
                [self::json($row['payload']), $row['status'], time(), $row['next_at'], $row['id'], $row['revision']]
            );
            if ($updated !== 1) { throw new MissionException('concurrent_update_retry'); }
            ++$row['revision'];
            if ($row['kind'] === 'mission') { $this->indexDependencies($row); }
            if ($event !== null) {
                $this->appendEvent($row['id'], $event, $eventPayload);
            }
            return $row;
        });
    }

    /** The session a work left or works in. Its parent is the work that has it now: a later one, if it went on. */
    public function sessionOf(array $mission): ?array
    {
        $provider = \AgentWork\Domain\Provider::mission($mission);
        $key = \AgentWork\Domain\Provider::resourceKey($provider, (string) ($mission['payload']['session_id'] ?? ''));

        return $this->byKey('provider_session', 'provider', $key);
    }

    /** What the Agent answered, without its notes along the way. */
    public function answer(array $mission): string
    {
        $said = array_filter($this->lines($mission, []), static fn (array $line): bool => !$line[0]);

        return implode("\n\n", array_column($said, 1));
    }

    /**
     * The questions an Agent was answered, by the call that asked them, with what was chosen on their card. An answer
     * in words is a message of the thread: it is not told here a second time.
     *
     * @return array<string,list<array{question:string,answer:string}>>
     */
    public function questions(array $mission): array
    {
        $asked = [];
        foreach ($this->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            $payload = $operation['payload'];
            if ($operation['status'] !== 'done' || ($payload['name'] ?? '') !== MissionTools::ELICITATION) {
                continue;
            }
            $first = $payload['arguments'] ?? [];
            $reply = json_decode((string) ($payload['result']['output'] ?? ''), true) ?: [];
            $rows = [];
            foreach ([$first, ...array_values($first['more_questions'] ?? [])] as $place => $question) {
                $given = $place === 0 ? $reply : $reply['more'][$place - 1] ?? [];
                $answer = implode(', ', array_filter([...$given['selected'] ?? [], $given['text'] ?? '']));
                $rows[] = [
                    'question' => trim((string) ($question['question'] ?? '')),
                    'answer' => empty($payload['in_words']) ? $answer : '',
                ];
            }
            $asked[self::call($payload)] = $rows;
        }

        return $asked;
    }

    /**
     * What someone decided of the actions an Agent asked for, by the call that asked: the thread says it at that step.
     *
     * @return array<string,array{allowed:bool,actor_id:string}>
     */
    public function decisions(array $mission): array
    {
        $decided = [];
        foreach ($this->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            $payload = $operation['payload'];
            if (isset($payload['approval_decision'], $payload['approved_by'])) {
                $decided[self::call($payload)] = [
                    'allowed' => $payload['approval_decision'],
                    'actor_id' => $payload['approved_by'],
                ];
            }
        }

        return $decided;
    }

    /** The call an action answers: the end of its key, whatever the engine. */
    private static function call(array $operation): string
    {
        return substr((string) strrchr(':' . ($operation['key'] ?? ''), ':'), 1);
    }

    /**
     * What the person and the Agent told each other during a work, in the order the Agent read it, without its notes
     * along the way. What reached it through the chat is left out: the conversation has it.
     *
     * @return list<array{bool,string}> whether the person speaks, and the words
     */
    public function exchange(array $mission): array
    {
        return $this->lines($mission, $this->questions($mission));
    }

    /**
     * @param array<string,list<array{question:string,answer:string}>> $questions
     * @return list<array{bool,string}>
     */
    private function lines(array $mission, array $questions): array
    {
        $lines = ['' => []];
        foreach (array_reverse([...$this->all('item', $mission['workspace_id'], $mission['id'])]) as $row) {
            $item = $row['payload']['item'] ?? [];
            $answers = ($item['role'] ?? '') === 'assistant' && ($item['phase'] ?? null) !== 'commentary';
            $words = array_filter(
                $answers ? $item['content'] ?? [] : [],
                static fn (array $part): bool => ($part['type'] ?? '') === 'output_text',
            );
            $lines[$row['id']] = [[false, trim(implode("\n", array_column($words, 'text')))]];
            foreach ($questions[$item['call_id'] ?? $item['id'] ?? ''] ?? [] as $asked) {
                array_push($lines[$row['id']], [false, $asked['question']], [true, $asked['answer']]);
            }
        }
        foreach (array_reverse([...$this->all('command', $mission['workspace_id'], $mission['id'])]) as $command) {
            $payload = $command['payload'];
            $isSpoken = ($payload['type'] ?? '') === 'message' && isset($payload['actor_id']);
            if ($isSpoken && empty($payload['input']['via_chat'])) {
                $lines[$payload['follows'] ?? array_key_last($lines)][] = [true, trim($payload['text'])];
            }
        }

        return array_values(array_filter(
            array_merge(...array_values($lines)),
            static fn (array $line): bool => $line[1] !== '',
        ));
    }

    /** The last line of a work's thread: a message read now is read after it. */
    public function lastLine(array $mission): string
    {
        return $this->list('item', $mission['workspace_id'], $mission['id'], 1)[0]['id'] ?? '';
    }

    /**
     * Gives a session, with what was created at the provider for it, to the work that goes on in it. The first to
     * ask has it: a session answers one work at a time.
     */
    public function handOver(array $session, string $missionId): bool
    {
        return $this->transaction(function () use ($session, $missionId): bool {
            $taken = $this->db->executeStatement(
                "UPDATE agent_work_record SET parent_id = ?, status = 'active', revision = revision + 1, updated_at = ?"
                . ' WHERE id = ? AND revision = ?',
                [$missionId, time(), $session['id'], $session['revision']],
            ) === 1;
            if ($taken) {
                $this->db->executeStatement(
                    "UPDATE agent_work_record SET parent_id = ? WHERE parent_id = ? AND kind = 'provider_resource'",
                    [$missionId, $session['parent_id']],
                );
            }

            return $taken;
        });
    }

    /**
     * The records of a kind still under way (active or blocked) under any of these parents, the latest first:
     * one query for a whole list of folders (lot 4, 09/11).
     *
     * @param list<string> $parents
     */
    public function underWay(string $kind, string $workspace, array $parents): array
    {
        if ($parents === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($parents), '?'));
        $sql = 'SELECT * FROM agent_work_record WHERE kind = ? AND workspace_id = ? AND status IN (\'active\', \'blocked\')'
            . ' AND parent_id IN (' . $marks . ') ORDER BY created_at DESC, id DESC LIMIT 500';

        return array_map($this->decode(...), $this->db->fetchAllAssociative($sql, [$kind, $workspace, ...array_values($parents)]));
    }

    public function list(string $kind, string $workspace, ?string $parent = null, int $limit = 100, int $offset = 0): array
    {
        $sql = 'SELECT * FROM agent_work_record WHERE kind = ? AND workspace_id = ?';
        $params = [$kind, $workspace];
        if ($parent !== null) { $sql .= ' AND parent_id = ?'; $params[] = $parent; }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min($limit, 500)) . ' OFFSET ' . max(0, $offset);
        return array_map($this->decode(...), $this->db->fetchAllAssociative($sql, $params));
    }

    /**
     * Lists records of one kind in a workspace matching any of the given statuses, newest first.
     * Filters by status directly in SQL so finished or cancelled history never crowds out live work.
     *
     * @param list<string> $statuses
     * @return list<array<string,mixed>>
     */
    public function listByStatuses(string $kind, string $workspace, array $statuses, int $limit = 500, int $offset = 0): array
    {
        $clean = array_values(array_filter($statuses, static fn (mixed $s): bool => is_string($s) && $s !== ''));
        if ($clean === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($clean), '?'));
        $sql = "SELECT * FROM agent_work_record WHERE kind = ? AND workspace_id = ? AND status IN ({$placeholders})"
            . ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min($limit, 500)) . ' OFFSET ' . max(0, $offset);

        return array_map(
            $this->decode(...),
            $this->db->fetchAllAssociative($sql, [$kind, $workspace, ...$clean]),
        );
    }

    /**
     * Les demandes terminées dans une fenêtre, tous espaces confondus.
     *
     * La date de fin vit dans le payload, que le stockage ne sait pas filtrer :
     * on borne donc sur la création, largement, et on trie en PHP. Une demande
     * dure au plus quelques heures, la marge d'une semaine les couvre toutes.
     *
     * @return list<array<string,mixed>>
     */
    public function finishedBetween(int $from, int $to): array
    {
        // ponytail: borne basse seulement. Une demande dure au plus quelques
        // heures, mais borner aussi par le haut supposerait que l'horloge qui a
        // écrit la création et celle qui lit le rapport sont d'accord.
        $rows = array_map($this->decode(...), $this->db->fetchAllAssociative(
            "SELECT * FROM agent_work_record WHERE kind = 'mission' AND created_at >= ? ORDER BY created_at",
            [$from - 604800]));

        return array_values(array_filter($rows, static function (array $row) use ($from, $to): bool {
            $finished = $row['payload']['finished_at'] ?? null;
            return is_int($finished) && $finished >= $from && $finished < $to;
        }));
    }

    /** Independent sequence: token deltas must not invalidate business revisions. */
    public function appendEvent(string $missionId, string $type, array $payload): void
    {
        $this->transaction(function () use ($missionId, $type, $payload) {
            $mission = $this->get($missionId);
            $guard = $this->create('event_sequence', $mission['workspace_id'], $mission['owner_id'], $missionId, [], $missionId);
            $this->db->executeStatement('UPDATE agent_work_record SET revision = revision + 1 WHERE id = ?', [$guard['id']]);
            $sequence = max((int) $this->db->fetchOne('SELECT revision FROM agent_work_record WHERE id = ?', [$guard['id']]), 1 + (int) $this->db->fetchOne('SELECT MAX(sequence) FROM agent_work_event WHERE mission_id = ?', [$missionId]));
            $this->db->insert('agent_work_event', ['mission_id' => $missionId, 'sequence' => $sequence, 'type' => $type, 'payload' => self::json($payload), 'created_at' => time()]);
        });
    }

    public function due(string $kind, int $limit = 20): array
    {
        return array_map($this->decode(...), $this->db->fetchAllAssociative(
            "SELECT * FROM agent_work_record WHERE kind = ? AND status IN ('pending', 'active') AND next_at <= ? AND lease_until < ? ORDER BY next_at, created_at LIMIT " . max(1, min($limit, 100)),
            [$kind, time(), time()]));
    }
    /** Les enregistrements d'un état, tous espaces confondus : ce qu'une tâche de fond doit reprendre. */
    public function withStatus(string $kind, string $status, int $limit = 100): array
    {
        return array_map($this->decode(...), $this->db->fetchAllAssociative(
            "SELECT * FROM agent_work_record WHERE kind = ? AND status = ? ORDER BY updated_at LIMIT " . max(1, min($limit, 500)), [$kind, $status]));
    }
    public function all(string $kind, string $workspace, ?string $parent = null): iterable
    {
        for ($offset = 0; ; $offset += 100) {
            $rows = $this->list($kind, $workspace, $parent, 100, $offset);
            foreach ($rows as $row) { yield $row; }
            if (count($rows) < 100) { return; }
        }
    }

    /**
     * Ce qu'ont réellement coûté les derniers travaux réussis d'un Agent, du
     * plus récent au plus ancien. Seulement ceux de sa composition actuelle :
     * de nouvelles compétences changent ce que coûte la même demande (essai du
     * 30/12, arrêté à 198 crédits d'après des travaux d'avant).
     *
     * @return list<float>
     */
    public function recentAgentCosts(string $agentId, string $combination, int $limit = 10): array
    {
        $costs = [];
        $sql = "SELECT payload FROM agent_work_record WHERE kind = 'mission' AND status = 'succeeded'"
            . ' AND payload LIKE ? AND payload LIKE ? ORDER BY updated_at DESC LIMIT ' . max(1, min($limit, 50));
        $made = [
            '%"agent_definition_id":' . json_encode($agentId) . '%',
            '%"profile_combination":' . json_encode($combination) . '%',
        ];
        foreach ($this->db->fetchFirstColumn($sql, $made) as $payload) {
            $charged = json_decode((string) $payload, true)['charged_credits'] ?? null;
            if (is_numeric($charged) && $charged > 0) { $costs[] = (float) $charged; }
        }
        return $costs;
    }

    public function claim(string $id, int $seconds = 120): ?string
    {
        $token = bin2hex(random_bytes(16));
        return $this->db->executeStatement('UPDATE agent_work_record SET lease_token = ?, lease_until = ? WHERE id = ? AND lease_until < ?', [$token, time() + $seconds, $id, time()]) === 1 ? $token : null;
    }

    public function renewLease(string $id, string $token, int $seconds = 300): void
    {
        // MySQL compte les lignes modifiées, pas trouvées : deux renouvellements dans la même seconde
        // donnent 0 alors que le bail est toujours tenu. On relit avant de le déclarer perdu.
        if ($this->db->executeStatement('UPDATE agent_work_record SET lease_until = ? WHERE id = ? AND lease_token = ? AND lease_until >= ?', [time() + $seconds, $id, $token, time()]) !== 1
            && $this->db->fetchOne('SELECT 1 FROM agent_work_record WHERE id = ? AND lease_token = ? AND lease_until >= ?', [$id, $token, time()]) === false) {
            throw new \AgentWork\Domain\MissionException('mission_lease_lost');
        }
    }
    public function release(string $id, string $token): void
    {
        $this->db->executeStatement('UPDATE agent_work_record SET lease_token = NULL, lease_until = 0 WHERE id = ? AND lease_token = ?', [$id, $token]);
    }

    public function events(string $mission, int $after = 0): array
    {
        return array_map(function (array $r): array { $r['payload'] = json_decode($r['payload'], true, 512, JSON_THROW_ON_ERROR); return $r; },
            $this->db->fetchAllAssociative('SELECT * FROM agent_work_event WHERE mission_id = ? AND sequence > ? ORDER BY sequence LIMIT 200', [$mission, max(0, $after)]));
    }

    public function delete(string $id): void { $this->db->delete('agent_work_record', ['id' => $id]); }
    /** Records of a kind whose payload names an identifier, across workspaces: an administrator's clean-up. */
    public function referencing(string $kind, string $id, int $limit = 1000): array
    {
        return array_map($this->decode(...), $this->db->fetchAllAssociative(
            'SELECT * FROM agent_work_record WHERE kind = ? AND payload LIKE ? ORDER BY created_at LIMIT ' . max(1, min($limit, 5000)),
            [$kind, '%' . addcslashes($id, '%_\\') . '%']));
    }
    public function history(string $workspace, string $missionId, ?string $before = null): array
    {
        $sql = "SELECT * FROM agent_work_record WHERE workspace_id = ? AND parent_id = ? AND kind IN ('command','item','operation','attempt','artifact','subagent')";
        $parameters = [$workspace, $missionId];
        if ($before !== null && $before !== '') {
            $cursor = $this->get($before, $workspace);
            if ($cursor['parent_id'] !== $missionId) { throw new MissionException('invalid_history_cursor', 422); }
            $sql .= ' AND (created_at < ? OR (created_at = ? AND id < ?))';
            array_push($parameters, $cursor['created_at'], $cursor['created_at'], $cursor['id']);
        }
        return array_map($this->decode(...), $this->db->fetchAllAssociative($sql . ' ORDER BY created_at DESC, id DESC LIMIT 51', $parameters));
    }

    public function owned(string $owner): array
    {
        return array_map($this->decode(...), $this->db->fetchAllAssociative('SELECT * FROM agent_work_record WHERE owner_id = ? ORDER BY created_at, id', [$owner]));
    }
    public function indexDependencies(array $mission): void
    {
        if (!$this->db->createSchemaManager()->tablesExist(['agent_work_dependency'])) { return; }
        // Historical dependencies remain until Privacy explicitly erases them.
        $targets = array_map(fn ($r) => [$r['target_type'], $r['target_id']], $this->db->fetchAllAssociative('SELECT target_type, target_id FROM agent_work_dependency WHERE mission_id = ?', [$mission['id']]));
        $targets[] = ['user', $mission['owner_id']];
        foreach ($mission['payload']['collaborators'] ?? [] as $id) { $targets[] = ['user', $id]; }
        if (!empty($mission['payload']['conversation_id'])) {
            $targets[] = ['conversation', $mission['payload']['conversation_id']];
        }
        $configurationId = $mission['payload']['configuration']['published_version_id'] ?? $mission['payload']['published_version_id'] ?? null;
        if (is_string($configurationId) && $configurationId !== '') {
            try {
                $configuration = $this->get($configurationId);
                if ($configuration['kind'] === 'configuration') {
                    $targets[] = ['configuration', $configurationId];
                    $targets[] = ['user', $configuration['owner_id']];
                }
            } catch (MissionException) {
                // Historical references are retained below. A missing definition
                // must not prevent Privacy from indexing every other subject.
                $targets[] = ['configuration', $configurationId];
            }
        }
        foreach ($mission['payload']['sources'] ?? [] as $source) {
            $targets[] = [$source['type'], $source['id']];
            if (!empty($source['delegation_id'])) {
                $targets[] = ['delegation', $source['delegation_id']];
                try { $grant = $this->get($source['delegation_id'], $mission['workspace_id']); $targets[] = ['user', $grant['owner_id']]; } catch (MissionException) {}
            }
        }
        foreach ($mission['payload']['configuration']['connections'] ?? [] as $connection) {
            if (!empty($connection['connection_id'])) { $targets[] = ['connection', $connection['connection_id']]; }
            if (!empty($connection['delegation_id'])) {
                $targets[] = ['delegation', $connection['delegation_id']];
                try { $grant = $this->get($connection['delegation_id'], $mission['workspace_id']); $targets[] = ['user', $grant['owner_id']]; } catch (MissionException) {}
            }
        }
        foreach ($this->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if (!empty($operation['payload']['context']['owner_id'])) { $targets[] = ['user', $operation['payload']['context']['owner_id']]; }
        }
        foreach ($this->all('command', $mission['workspace_id'], $mission['id']) as $command) { $targets[] = ['user', $command['owner_id']]; }
        foreach (['artifact_review', 'notification', 'operator_command', 'provider_file', 'operation_review'] as $kind) {
            foreach ($this->all($kind, $mission['workspace_id'], $mission['id']) as $related) { $targets[] = ['user', $related['owner_id']]; }
        }
        // New operation/audit kinds must not escape the cross-owner Privacy index.
        // Some durable records are owned by a service account while their payload
        // names a beneficiary, delegant, approver or importer. Index both forms.
        foreach ($this->db->fetchAllAssociative('SELECT owner_id, payload FROM agent_work_record WHERE parent_id = ? AND workspace_id = ?', [$mission['id'], $mission['workspace_id']]) as $related) {
            if ($related['owner_id'] !== \AgentWork\Application\MissionAccountingArchive::OWNER) { $targets[] = ['user', $related['owner_id']]; }
            $payload = json_decode($related['payload'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($this->personalReferences($payload) as $actor) { $targets[] = ['user', $actor]; }
        }
        foreach ($this->all('attempt', $mission['workspace_id'], $mission['id']) as $attempt) {
            foreach ($attempt['payload']['sources'] ?? [] as $source) {
                $targets[] = [$source['type'], $source['id']];
                if (!empty($source['delegation_id'])) { $targets[] = ['delegation', $source['delegation_id']]; }
            }
        }
        foreach ($this->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
            if (!empty($artifact['payload']['document_id'])) { $targets[] = ['library_item', $artifact['payload']['document_id']]; }
        }
        if ($this->em) {
            $descriptors = new \Access\Domain\Services\AccessResourceDescriptorFactory();
            foreach ($targets as [$type, $id]) {
                $class = match ($type) {
                    'library_item' => \Ai\Domain\Entities\AbstractLibraryItemEntity::class,
                    'work_folder' => \WorkFolder\Domain\Entities\WorkFolderEntity::class,
                    'assistant' => \Assistant\Domain\Entities\AssistantEntity::class,
                    'preset' => \Preset\Domain\Entities\PresetEntity::class,
                    'data_unit' => \Dataset\Domain\Entities\AbstractDataUnitEntity::class,
                    'rag_document' => \Rag\Domain\Entities\RagRemoteDocumentEntity::class,
                    'sharepoint_binding' => \Microsoft\Domain\Entities\SharePointBindingEntity::class,
                    default => null,
                };
                if ($class === null || !\Ramsey\Uuid\Uuid::isValid($id)) { continue; }
                $entity = $this->em->find($class, new \Shared\Domain\ValueObjects\Id($id));
                if (!$entity) { continue; }
                if ($entity instanceof \Rag\Domain\Entities\RagRemoteDocumentEntity) {
                    $provenance = $entity->getProvenance(); $visited = [];
                    while ($provenance && !isset($visited[(string) $provenance->getId()])) {
                        $visited[(string) $provenance->getId()] = true;
                        if ($provenance->getActor()) { $targets[] = ['user', (string) $provenance->getActor()->getId()]; }
                        $provenance = $provenance->getPreviousVersion();
                    }
                    $entity = $entity->getBinding();
                }
                if ($entity instanceof \Microsoft\Domain\Entities\SharePointBindingEntity) {
                    $targets[] = ['sharepoint_binding', (string) $entity->getId()];
                    $targets[] = ['connection', (string) $entity->getSite()->getConnection()->getId()];
                    $entity = $entity->getWorkFolder();
                }
                $descriptor = $descriptors->describe($entity);
                if ($descriptor->owner) { $targets[] = ['user', (string) $descriptor->owner->getId()]; }
            }
        }
        $this->db->delete('agent_work_dependency', ['mission_id' => $mission['id']]);
        $seen = [];
        foreach ($targets as [$type, $id]) {
            if (isset($seen[$type . ':' . $id])) { continue; } $seen[$type . ':' . $id] = true;
            $this->db->insert('agent_work_dependency', ['mission_id' => $mission['id'], 'workspace_id' => $mission['workspace_id'], 'target_type' => $type, 'target_id' => $id]);
        }
    }
    /**
     * What a person asked their Agents in a conversation, oldest first: the latest ones only.
     *
     * @return list<array<string,mixed>>
     */
    public function ofConversation(string $conversation, string $workspace, string $owner, int $limit): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT r.* FROM agent_work_dependency d JOIN agent_work_record r ON r.id = d.mission_id'
            . " WHERE d.target_type = 'conversation' AND d.target_id = ? AND d.workspace_id = ?"
            . " AND r.kind = 'mission' AND r.owner_id = ? ORDER BY r.id DESC LIMIT " . max(1, $limit),
            [$conversation, $workspace, $owner],
        );

        return array_reverse(array_map($this->decode(...), $rows));
    }

    /** What a person's Agents did, the latest first, from the action given on. */
    public function actionsOf(string $workspace, string $owner, ?string $before, int $limit): array
    {
        return array_map($this->decode(...), $this->db->fetchAllAssociative(
            "SELECT * FROM agent_work_record WHERE kind = 'operation' AND workspace_id = ? AND owner_id = ?"
            . ($before === null ? '' : ' AND id < ?') . ' ORDER BY id DESC LIMIT ' . max(1, $limit),
            [$workspace, $owner, ...($before === null ? [] : [$before])],
        ));
    }

    public function affectedMissions(string $type, string $id): array
    {
        if (!$this->db->createSchemaManager()->tablesExist(['agent_work_dependency'])) { return []; }
        return array_map($this->get(...), $this->db->fetchFirstColumn('SELECT d.mission_id FROM agent_work_dependency d JOIN agent_work_record r ON r.id = d.mission_id WHERE d.target_type = ? AND d.target_id = ?', [$type, $id]));
    }
    public function purgeEvents(string $missionId): void { $this->db->delete('agent_work_event', ['mission_id' => $missionId]); }
    /**
     * Une place pour travailler (26/09) : au plus $workspaceLimit travaux par espace, pour
     * qu'un client ne prenne pas la place des autres, et au plus $limit sur la plateforme,
     * simple garde-fou technique. null : pas de limite à ce niveau.
     */
    public function sessionSlot(array $mission, ?int $limit, ?int $workspaceLimit = null): bool
    {
        return $this->transaction(function () use ($mission, $limit, $workspaceLimit) {
            $guard = $this->create('admission', 'system', 'system', 'sessions', []);
            $this->db->executeStatement('UPDATE agent_work_record SET revision = revision + 1 WHERE id = ?', [$guard['id']]);
            $existing = $this->db->fetchAssociative("SELECT * FROM agent_work_record WHERE kind = 'session_slot' AND parent_id = ?", [$mission['id']]);
            if ($existing && $existing['status'] === 'active') { return true; }
            // Un travail en pause (budget, accord, réponse attendue) ne travaille pas : il ne garde
            // pas la place. Le 25/09, un travail « waiting_budget » depuis 6 h bloquait tous les autres.
            // À la reprise, ClaudeMissionRunner::slot() repasse ici avant de relancer la session.
            if ($workspaceLimit !== null && ($workspaceLimit < 1 || count($this->slotHolders($mission['workspace_id'])) >= $workspaceLimit)) { return false; }
            if ($limit !== null && ($limit < 1 || count($this->slotHolders()) >= $limit)) { return false; }
            $slot = $this->create('session_slot', $mission['workspace_id'], $mission['owner_id'], $mission['id'], [], $mission['id'], 'active');
            if ($slot['status'] !== 'active') { $slot['status'] = 'active'; $this->save($slot); }
            return true;
        });
    }
    /** @return list<array> Les travaux qui occupent une place, ceux qu'un travail « queued » attend. */
    public function slotHolders(?string $workspace = null): array
    {
        return array_map(fn ($row) => $this->decode($row), $this->db->fetchAllAssociative("SELECT m.* FROM agent_work_record s JOIN agent_work_record m ON m.id = s.parent_id
            WHERE s.kind = 'session_slot' AND s.status = 'active' AND m.status NOT IN
                ('waiting_user', 'waiting_approval', 'waiting_budget', 'paused')"
            . ($workspace === null ? '' : ' AND s.workspace_id = ?') . ' ORDER BY s.created_at', $workspace === null ? [] : [$workspace]));
    }
    public function releaseSessionSlot(array $mission): void
    {
        $this->db->executeStatement("UPDATE agent_work_record SET status = 'done', revision = revision + 1 WHERE kind = 'session_slot' AND parent_id = ?", [$mission['id']]);
    }

    public static function json(array $value): string { return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    public static function fingerprint(array $value): string
    {
        $sort = function (array $v) use (&$sort): array { if (!array_is_list($v)) { ksort($v); } foreach ($v as &$entry) { if (is_array($entry)) { $entry = $sort($entry); } } return $v; };
        return hash('sha256', self::json($sort($value)));
    }
    /** @return list<string> */
    private function personalReferences(array $payload): array
    {
        $single = ['actor_id', 'approver_id', 'approved_by', 'reviewed_by', 'reconciled_by', 'created_by', 'importer_id',
            'recipient_id', 'beneficiary_id', 'delegant_id', 'delegated_by', 'account_owner_id', 'contributor_id', 'owner_id'];
        $multiple = ['contributors', 'collaborators', 'beneficiaries', 'recipients'];
        $found = [];
        $walk = function (array $value) use (&$walk, &$found, $single, $multiple): void {
            foreach ($value as $key => $entry) {
                if (in_array((string) $key, $single, true) && is_string($entry) && $entry !== '') { $found[$entry] = true; }
                if (in_array((string) $key, $multiple, true) && is_array($entry)) {
                    foreach ($entry as $id) { if (is_string($id) && $id !== '') { $found[$id] = true; } }
                }
                if (is_array($entry)) { $walk($entry); }
            }
        };
        $walk($payload);
        return array_keys($found);
    }
    private function decode(array $row): array
    {
        $row['payload'] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        foreach (['revision', 'created_at', 'updated_at', 'next_at', 'lease_until'] as $key) { $row[$key] = (int) $row[$key]; }
        return $row;
    }
}
