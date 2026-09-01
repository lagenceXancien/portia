<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\WebResearch;

interface WebResearchProviderInterface
{
    public function isConfigured(): bool;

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
