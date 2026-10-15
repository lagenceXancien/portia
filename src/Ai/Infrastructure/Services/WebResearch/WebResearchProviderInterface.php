<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

interface WebResearchProviderInterface
{
    public function isConfigured(): bool;

    /**
     * Returns a finite, conservative upper bound before a paid provider call.
     *
     * @param array<string,mixed> $payload
     */
    public function estimateMaximumCredits(string $operation, array $payload = []): int;

    /**
     * @param array<string,mixed> $payload
     */
    public function search(array $payload): WebResearchResponse;

    /**
     * @param array<string,mixed> $payload
     */
    public function scrape(array $payload): WebResearchResponse;

    /**
     * @param array<string,mixed> $payload
     */
    public function map(array $payload): WebResearchResponse;

    /**
     * @param array<string,mixed> $payload
     */
    public function crawl(array $payload): WebResearchResponse;

    public function crawlStatus(string $jobId): WebResearchResponse;
}
