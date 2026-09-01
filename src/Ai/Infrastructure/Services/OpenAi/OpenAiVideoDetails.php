<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\ValueObjects\State;
use stdClass;

final readonly class OpenAiVideoDetails
{
    public function __construct(
        public string $externalId,
        public State $state,
        public stdClass $details,
    ) {
    }
}
