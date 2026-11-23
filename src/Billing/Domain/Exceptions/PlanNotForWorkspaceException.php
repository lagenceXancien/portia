<?php

declare(strict_types=1);

namespace Billing\Domain\Exceptions;

use Exception;

/** A plan made for personal workspaces taken by a shared one, or the reverse (12/11). */
class PlanNotForWorkspaceException extends Exception
{
    public function __construct()
    {
        parent::__construct('This plan is not made for this kind of workspace.');
    }
}
