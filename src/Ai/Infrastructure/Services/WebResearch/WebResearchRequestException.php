<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

use RuntimeException;
use Throwable;

final class WebResearchRequestException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode ?? 0, $previous);
    }
}
