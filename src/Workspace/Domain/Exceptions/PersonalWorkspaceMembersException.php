<?php

declare(strict_types=1);

namespace Workspace\Domain\Exceptions;

use Exception;

/** A personal workspace holds nobody but its owner (12/11): working together needs a shared one. */
class PersonalWorkspaceMembersException extends Exception
{
    public function __construct()
    {
        parent::__construct('A personal workspace has no members. Create a shared workspace to work together.');
    }
}
