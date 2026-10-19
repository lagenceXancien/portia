<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

final readonly class PineconeTransportResponse
{
    /** @param array<string,string> $headers */
    public function __construct(public int $status, public array $headers, public string $body)
    {
    }
}
