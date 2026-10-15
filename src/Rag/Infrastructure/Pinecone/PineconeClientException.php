<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

use RuntimeException;

class PineconeClientException extends RuntimeException
{
    public function __construct(
        public readonly string $safeCode,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterMilliseconds = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($safeCode, previous: $previous);
    }
}
