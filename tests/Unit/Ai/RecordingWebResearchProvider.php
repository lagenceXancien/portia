<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;

final class RecordingWebResearchProvider implements WebResearchProviderInterface
{
    /** @var array<string,mixed> */
    public array $lastSearchPayload = [];

    /** @var list<array<string,mixed>> */
    public array $searchPayloads = [];

    /** @var array<string,mixed> */
    public array $lastScrapePayload = [];

    /** @var list<array<string,mixed>> */
    public array $scrapePayloads = [];

    /** @var array<string,mixed> */
    public array $lastMapPayload = [];

    /** @var array<string,mixed> */
    public array $lastCrawlPayload = [];

    public function __construct(
        private WebResearchResponse|array|null $searchResponse = null,
        private WebResearchResponse|array|null $scrapeResponse = null,
        private ?WebResearchResponse $mapResponse = null,
        private ?WebResearchResponse $crawlResponse = null,
    ) {}

    public function isConfigured(): bool
    {
        return true;
    }

    public function search(array $payload): WebResearchResponse
    {
        $this->lastSearchPayload = $payload;
        $this->searchPayloads[] = $payload;

        if (is_array($this->searchResponse)) {
            $response = array_shift($this->searchResponse);

            return $response instanceof WebResearchResponse
                ? $response
                : new WebResearchResponse(['success' => true, 'data' => ['web' => []]]);
        }

        return $this->searchResponse ?? new WebResearchResponse(['success' => true, 'data' => ['web' => []]]);
    }

    public function scrape(array $payload): WebResearchResponse
    {
        $this->lastScrapePayload = $payload;
        $this->scrapePayloads[] = $payload;

        if (is_array($this->scrapeResponse)) {
            $response = array_shift($this->scrapeResponse);
            if ($response instanceof \Throwable) {
                throw $response;
            }

            return $response instanceof WebResearchResponse
                ? $response
                : new WebResearchResponse(['success' => true, 'data' => ['summary' => '']]);
        }

        return $this->scrapeResponse ?? new WebResearchResponse(['success' => true, 'data' => ['summary' => '']]);
    }

    public function map(array $payload): WebResearchResponse
    {
        $this->lastMapPayload = $payload;

        return $this->mapResponse ?? new WebResearchResponse(['success' => true, 'links' => []]);
    }

    public function crawl(array $payload): WebResearchResponse
    {
        $this->lastCrawlPayload = $payload;

        return $this->crawlResponse ?? new WebResearchResponse(['success' => true, 'id' => 'crawl-job']);
    }

    public function crawlStatus(string $jobId): WebResearchResponse
    {
        return $this->crawlResponse ?? new WebResearchResponse(['success' => true, 'id' => $jobId, 'status' => 'completed']);
    }
}
