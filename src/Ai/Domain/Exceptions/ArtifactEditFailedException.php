<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Exception;
use Throwable;

/**
 * A patch could not be applied because its target text was missing or
 * ambiguous. The message is handed back to the model so it can retry with a
 * larger, uniquely identifying snippet.
 */
class ArtifactEditFailedException extends Exception
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** What to do about it: always our own words, never a caught error's, so it may be handed back as is. */
    public function advice(): string
    {
        return $this->getMessage();
    }
}
