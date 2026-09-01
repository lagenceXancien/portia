<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

/** Authenticated and byte-validated xAI upload ready for locked processing. */
final readonly class WebhookUpload
{
    public function __construct(
        public string $itemId,
        public string $videoContent,
        public string $replayDigest,
    ) {
    }
}
