<?php

declare(strict_types=1);

namespace User\Application\Services;

/**
 * What an admin.* event says, read back from its metadata (custom admin
 * roles, lot 5). Role identifiers become role names; a role deleted since
 * keeps its identifier.
 */
final class AdminJournalDetails
{
    /** @param array<string,string> $roles role id => name */
    public function __construct(private array $roles)
    {
    }

    /**
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    public function describe(string $event, array $metadata): array
    {
        return match ($event) {
            'admin.role_changed' => [
                'action' => (string) ($metadata['action'] ?? ''),
                'role' => (string) ($metadata['role_label'] ?? ''),
                'added' => $this->rights($metadata, 'added'),
                'removed' => $this->rights($metadata, 'removed'),
            ],
            'admin.role_assigned' => [
                'previous_role' => $this->role($metadata['previous_role'] ?? null),
                'new_role' => $this->role($metadata['new_role'] ?? null),
            ],
            'admin.account_change' => [
                'status' => isset($metadata['new_status']) ? (int) $metadata['new_status'] : null,
                'role_changed' => ($metadata['admin_role_changed'] ?? false) || ($metadata['role_changed'] ?? false),
                'new_role' => $this->role($metadata['new_admin_role_id'] ?? null),
            ],
            default => [],
        };
    }

    /**
     * The rights of « added » or « removed », gathered from their pieces
     * (added, added.2…) and given back their « admin. » prefix.
     *
     * @param array<string,mixed> $metadata
     * @return list<string>
     */
    private function rights(array $metadata, string $label): array
    {
        $rights = [];
        foreach ($metadata as $key => $value) {
            if ($key !== $label && !str_starts_with((string) $key, $label . '.')) {
                continue;
            }
            foreach (explode(',', (string) $value) as $right) {
                if (trim($right) !== '') {
                    $rights[] = 'admin.' . trim($right);
                }
            }
        }

        return $rights;
    }

    private function role(mixed $roleId): ?string
    {
        if (!is_string($roleId) || $roleId === '') {
            return null;
        }

        return $this->roles[$roleId] ?? $roleId;
    }
}
