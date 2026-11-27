<?php

declare(strict_types=1);

namespace User\Application\Services;

use Doctrine\DBAL\Connection;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\AdminRoleRepositoryInterface;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Role;

/**
 * The back-office log (custom admin roles, lot 5): the admin.* events of the
 * sealed security journal, newest first. The journal keeps pseudonyms, not
 * identifiers; they are matched back here against the roles and the
 * accounts, as AdminAccessLog does for the workspaces. Read-only.
 */
class AdminJournal
{
    /** The events the back-office writes, for the filter of the page. */
    public const EVENTS = ['admin.role_changed', 'admin.role_assigned', 'admin.account_change'];

    /** Accounts read at most to name the people of one page. */
    private const SCAN = 5000;

    public function __construct(
        private Connection $connection,
        private SecurityAuditTrail $trail,
        private UserRepositoryInterface $users,
        private AdminRoleRepositoryInterface $roles,
    ) {
    }

    /**
     * One page of the log; `next` is the cursor of the following page, null at the end.
     *
     * @return array{entries: list<array<string,mixed>>, next: ?int}
     */
    public function page(?string $event = null, ?int $before = null, int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->rows($event, $before, $limit + 1);
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = (int) $rows[$limit - 1]['sequence_id'];
        }
        $names = $this->names($rows);
        $entries = [];
        foreach ($rows as $row) {
            $entries[] = $this->entry($row, $names);
        }

        return ['entries' => $entries, 'next' => $next];
    }

    /** @return list<array<string,mixed>> */
    private function rows(?string $event, ?int $before, int $limit): array
    {
        $sql = 'SELECT sequence_id, occurred_at, event_type, outcome, actor_type, actor_ref, subject_type,'
            . ' subject_ref, metadata, key_version FROM security_audit_log WHERE event_type LIKE ?';
        $parameters = ['admin.%'];
        if ($event !== null) {
            $sql .= ' AND event_type = ?';
            $parameters[] = $event;
        }
        if ($before !== null) {
            $sql .= ' AND sequence_id < ?';
            $parameters[] = $before;
        }

        return $this->connection->fetchAllAssociative($sql . ' ORDER BY sequence_id DESC LIMIT ' . $limit, $parameters);
    }

    /**
     * @param array<string,mixed> $row
     * @param array{refs: array<string,array{name:string,email:string}>, roles: array<string,string>} $names
     * @return array<string,mixed>
     */
    private function entry(array $row, array $names): array
    {
        $version = (int) $row['key_version'];
        $metadata = json_decode((string) $row['metadata'], true);
        $metadata = is_array($metadata) ? $metadata : [];
        $subject = $names['refs'][$this->key($version, 'subject', (string) $row['subject_type'], $row['subject_ref'])]
            ?? null;
        if ($subject === null && $row['subject_type'] === 'admin_role') {
            $subject = $names['roles']['ref:' . $version . ':' . $row['subject_ref']] ?? null;
        }

        return [
            'id' => (int) $row['sequence_id'],
            'at' => (string) $row['occurred_at'],
            'event' => (string) $row['event_type'],
            'outcome' => (string) $row['outcome'],
            'actor' => $names['refs'][$this->key($version, 'actor', (string) $row['actor_type'], $row['actor_ref'])]
                ?? null,
            'subject_type' => (string) $row['subject_type'],
            'subject' => is_string($subject) ? ['name' => $subject, 'email' => ''] : $subject,
            'details' => (new AdminJournalDetails($names['roles']))->describe((string) $row['event_type'], $metadata),
        ];
    }

    /**
     * The names behind the pseudonyms of these rows: every role, every
     * back-office account, then the other accounts until each one is found.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{refs: array<string,array{name:string,email:string}>, roles: array<string,string>}
     */
    private function names(array $rows): array
    {
        $wanted = $this->wanted($rows);
        $names = ['refs' => [], 'roles' => []];
        if ($wanted === []) {
            return $names;
        }
        foreach ($this->roles->all() as $role) {
            $roleId = (string) $role->getId();
            $names['roles'][$roleId] = $role->getName();
            foreach ($this->pseudonyms('subject', 'admin_role', $roleId) as $version => $ref) {
                $names['roles']['ref:' . $version . ':' . $ref] = $role->getName();
            }
        }
        $this->nameAccounts($this->users->filterByRole(Role::ADMIN), $wanted, $names['refs']);
        if (array_diff_key($wanted, $names['refs']) !== []) {
            $this->nameAccounts($this->users, $wanted, $names['refs']);
        }

        return $names;
    }

    /**
     * The (domain, type) pairs of the people to name, keyed like the names.
     *
     * @param list<array<string,mixed>> $rows
     * @return array<string,array{0:string,1:string}>
     */
    private function wanted(array $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            $version = (int) $row['key_version'];
            if ($row['actor_ref'] !== null) {
                $wanted[$this->key($version, 'actor', (string) $row['actor_type'], $row['actor_ref'])]
                    = ['actor', (string) $row['actor_type']];
            }
            if ($row['subject_ref'] !== null && $row['subject_type'] === 'account') {
                $wanted[$this->key($version, 'subject', 'account', $row['subject_ref'])] = ['subject', 'account'];
            }
        }

        return $wanted;
    }

    /**
     * @param iterable<UserEntity> $accounts
     * @param array<string,array{0:string,1:string}> $wanted
     * @param array<string,array{name:string,email:string}> $found
     */
    private function nameAccounts(iterable $accounts, array $wanted, array &$found): void
    {
        $pairs = array_unique(array_map(static fn (array $pair): string => implode("\0", $pair), $wanted));
        $read = 0;
        foreach ($accounts as $account) {
            $person = [
                'name' => trim($account->getFirstName()->value . ' ' . $account->getLastName()->value),
                'email' => (string) $account->getEmail()?->value,
            ];
            foreach ($pairs as $pair) {
                [$domain, $type] = explode("\0", $pair);
                foreach ($this->pseudonyms($domain, $type, (string) $account->getId()) as $version => $ref) {
                    $found[$this->key($version, $domain, $type, $ref)] ??= $person;
                }
            }
            if (array_diff_key($wanted, $found) === [] || ++$read >= self::SCAN) {
                return;
            }
        }
    }

    /** @return array<int,string> */
    private function pseudonyms(string $domain, string $type, string $identifier): array
    {
        try {
            return $this->trail->pseudonyms($domain, $type, $identifier);
        } catch (Throwable) {
            // Without a keyring nothing was written: nothing to name either.
            return [];
        }
    }

    private function key(int $version, string $domain, string $type, mixed $ref): string
    {
        return $version . ':' . $domain . ':' . $type . ':' . (string) $ref;
    }
}
