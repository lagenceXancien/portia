<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

final class PineconeUnknownOutcomeException extends PineconeClientException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('PINECONE_UNKNOWN_OUTCOME', previous: $previous);
    }
}
