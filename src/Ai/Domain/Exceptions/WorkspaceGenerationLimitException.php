<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use RuntimeException;

/**
 * The workspace already has as many chat generations running as it is
 * allowed at once. Unlike GenerationInProgressException this is not about
 * one conversation: every run holds a PHP worker for up to ten minutes, so
 * one account must not be able to exhaust the pool for everyone.
 */
final class WorkspaceGenerationLimitException extends RuntimeException
{
    public function __construct(public readonly int $limit)
    {
        parent::__construct(sprintf(
            'This workspace already has %d generations running. Wait for one of them to finish.',
            $limit
        ));
    }
}
