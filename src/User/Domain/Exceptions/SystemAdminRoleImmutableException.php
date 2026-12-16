<?php

declare(strict_types=1);

namespace User\Domain\Exceptions;

use DomainException;

/** The system role holds every right by construction: nothing on it can change. */
class SystemAdminRoleImmutableException extends DomainException
{
    public function __construct()
    {
        parent::__construct('The system admin role cannot be modified.');
    }
}
