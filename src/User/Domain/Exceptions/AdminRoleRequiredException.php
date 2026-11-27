<?php

declare(strict_types=1);

namespace User\Domain\Exceptions;

use DomainException;

/**
 * An account opens the back-office with a role, never with the bare ADMIN
 * flag: role = ADMIN and admin_role_id go together (invariant of lot 1).
 */
class AdminRoleRequiredException extends DomainException
{
    public function __construct()
    {
        parent::__construct('An admin role is required to open the back-office.');
    }
}
