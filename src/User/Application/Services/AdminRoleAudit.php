<?php

declare(strict_types=1);

namespace User\Application\Services;

use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;

/**
 * Writes the admin role events to the sealed security log (custom admin
 * roles, lot 3): admin.role_changed when a role is created, edited,
 * duplicated or deleted, with the rights added and removed;
 * admin.role_assigned when an account gets or loses a role. Best effort:
 * a log outage never undoes the change.
 */
class AdminRoleAudit
{
    /** The log keeps strings of 256 characters at most: longer lists go in several keys. */
    private const CHUNK = 240;

    public function __construct(private ?SecurityAuditTrail $trail = null)
    {
    }

    /**
     * @param list<string> $added
     * @param list<string> $removed
     */
    public function roleChanged(
        UserEntity $actor,
        AdminRoleEntity $role,
        string $action,
        array $added,
        array $removed,
    ): void {
        $metadata = ['action' => $action, 'role_label' => mb_substr($role->getName(), 0, 64)];
        $metadata += $this->chunks('added', $added) + $this->chunks('removed', $removed);

        $this->trail?->recordBestEffort(
            'admin.role_changed',
            'success',
            'user',
            (string) $actor->getId(),
            'admin_role',
            (string) $role->getId(),
            null,
            $metadata,
        );
    }

    public function roleAssigned(
        UserEntity $actor,
        UserEntity $target,
        ?AdminRoleEntity $before,
        ?AdminRoleEntity $after,
    ): void {
        $this->trail?->recordBestEffort(
            'admin.role_assigned',
            'success',
            'user',
            (string) $actor->getId(),
            'account',
            (string) $target->getId(),
            null,
            [
                'previous_role' => $before === null ? null : (string) $before->getId(),
                'new_role' => $after === null ? null : (string) $after->getId(),
            ],
        );
    }

    /**
     * The keys without their « admin. » prefix, comma-separated, cut in
     * pieces the log accepts: added, added.2, added.3…
     *
     * @param list<string> $keys
     * @return array<string, string>
     */
    private function chunks(string $label, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $short = array_map(static fn (string $key): string => preg_replace('/\Aadmin\./', '', $key) ?? $key, $keys);
        $pieces = [];
        $current = '';
        foreach ($short as $key) {
            $candidate = $current === '' ? $key : $current . ',' . $key;
            if (strlen($candidate) > self::CHUNK) {
                $pieces[] = $current;
                $candidate = $key;
            }
            $current = $candidate;
        }
        $pieces[] = $current;

        $metadata = [];
        foreach ($pieces as $index => $piece) {
            $metadata[$index === 0 ? $label : $label . '.' . ($index + 1)] = $piece;
        }

        return $metadata;
    }
}
