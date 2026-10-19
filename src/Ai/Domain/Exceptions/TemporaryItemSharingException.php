<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Throwable;

/**
 * Raised when a temporary (private-mode) item is asked to be shared with the
 * workspace, made public or published to the community. It is purged at
 * expiry and reachable only from its own session, so any link to it would
 * break; it has to be saved first.
 */
class TemporaryItemSharingException extends DomainException
{
    public function __construct(
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            'Temporary items cannot be shared. Save the item first.',
            $code,
            $previous
        );
    }
}
