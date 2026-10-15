<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

interface PineconeTransportInterface
{
    public function send(PineconeTransportRequest $request): PineconeTransportResponse;
}
