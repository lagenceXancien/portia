<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

final readonly class VerifiedWebhook
{
    public function __construct(
        public string $requestId,
        public string $userId,
        public int $timestamp,
        public string $replayDigest,
    ) {
    }
}
