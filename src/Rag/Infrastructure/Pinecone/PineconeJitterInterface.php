<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

interface PineconeJitterInterface
{
    public function milliseconds(int $maximum): int;
}
