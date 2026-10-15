<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

final readonly class SystemPineconeDelay implements PineconeDelayInterface
{
    public function waitMilliseconds(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }
}
