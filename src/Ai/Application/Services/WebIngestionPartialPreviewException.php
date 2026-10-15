<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use RuntimeException;
use Throwable;

final class WebIngestionPartialPreviewException extends RuntimeException
{
    /**
     * @param array<string,mixed> $result
     */
    public function __construct(
        public readonly int $credits,
        public readonly array $result,
        Throwable $previous,
    ) {
        parent::__construct(
            'A Web preview map failed after partial provider usage.',
            previous: $previous,
        );
    }
}
