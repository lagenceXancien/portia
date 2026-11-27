<?php

declare(strict_types=1);

namespace User\Domain\Exceptions;

use DomainException;

/**
 * A guardrail of the admin roles refused the change (custom admin roles,
 * lot 3). The reason is a stable code the API returns as is:
 *
 * - system_role: the system role is never edited, renamed or deleted;
 * - last_super_admin: the last active super administrator would be lost;
 * - own_role: nobody changes their own role;
 * - roles_manage_required: assigning a role needs admin.roles.manage;
 * - role_in_use: a role still held by accounts cannot be deleted;
 * - unknown_permission: a key is not in the catalogue;
 * - name_taken: another role already has this name.
 */
class AdminRoleRefusedException extends DomainException
{
    /** @param array<string, scalar> $details */
    public function __construct(public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct('The admin role change was refused: ' . $reason . '.');
    }
}
