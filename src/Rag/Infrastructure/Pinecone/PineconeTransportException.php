<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

use RuntimeException;

final class PineconeTransportException extends RuntimeException
{
    public function __construct(public readonly bool $requestMayHaveBeenAccepted)
    {
        parent::__construct('PINECONE_TRANSPORT_FAILURE');
    }
}
