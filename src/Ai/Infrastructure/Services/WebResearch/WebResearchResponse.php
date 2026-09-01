<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

final class WebResearchResponse
{
    /**
     * @param array<string,mixed> $payload
     */
    public function __construct(
        public readonly array $payload,
        public readonly int $creditsUsed = 0,
        public readonly ?string $id = null,
        public readonly ?string $warning = null,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function data(): array
    {
        $data = $this->payload['data'] ?? [];

        return is_array($data) ? $data : [];
    }
}
