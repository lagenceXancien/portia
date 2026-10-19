<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

use Shared\Domain\ValueObjects\Id;

interface PineconeCircuitBreakerInterface
{
    public function assertClosed(Id $workspaceId): void;
    public function recordSuccess(Id $workspaceId): void;
    public function recordFailure(Id $workspaceId, string $safeCode): void;
}
