<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use stdClass;

final readonly class VerifiedOpenAiWebhook
{
    public function __construct(
        public stdClass $payload,
        public string $externalId,
        public string $messageDigest,
    ) {
    }
}
