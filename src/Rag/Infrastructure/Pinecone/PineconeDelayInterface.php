<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

interface PineconeDelayInterface
{
    public function waitMilliseconds(int $milliseconds): void;
}
