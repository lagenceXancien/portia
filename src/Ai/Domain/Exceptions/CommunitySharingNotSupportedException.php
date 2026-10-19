<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Throwable;

/**
 * Raised when an item that the community feed does not carry is asked to be
 * published to it. The feed lists image and video generations only, so every
 * other kind of library item -- a conversation, a speech, a transcription --
 * has nowhere to land, and publishing it would only make it publicly
 * reachable for nobody's benefit.
 */
class CommunitySharingNotSupportedException extends DomainException
{
    public function __construct(
        public readonly string $type,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf(
                'Items of type "%s" cannot be shared to the community.',
                $type
            ),
            $code,
            $previous
        );
    }
}
