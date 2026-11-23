<?php

declare(strict_types=1);

namespace Workspace\Domain\Exceptions;

use Exception;

/** A workspace takes members under a plan of its own (12/11): it is the plan that says how many. */
class WorkspacePlanRequiredException extends Exception
{
    public function __construct()
    {
        parent::__construct('Subscribe to a plan to invite members.');
    }
}
