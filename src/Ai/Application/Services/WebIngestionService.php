<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\WebIngestionJobEntity;
use Billing\Domain\ValueObjects\CreditCount;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Stable facade for the Work Folder Web ingestion API.
 */
final class WebIngestionService
{
    public function __construct(
        private WebIngestionPreviewService $previews,
        private WebIngestionImportService $imports,
        private WebIngestionCrawlService $crawls,
        private WebIngestionScrapeService $scrapes,
    ) {
    }

    /**
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function preview(
        string $url,
        array $options = [],
        ?WorkFolderEntity $folder = null,
    ): array {
        return $this->previews->preview($url, $options, $folder);
    }

    /**
     * @param list<string> $urls
     * @param array<string,mixed> $metadata
     * @return array<int,array<string,mixed>>
     */
    public function importUrls(
        WorkFolderEntity $folder,
        UserEntity $user,
        array $urls,
        array $metadata = [],
    ): array {
        return $this->imports->importUrls(
            $folder,
            $user,
            $urls,
            $metadata,
        );
    }

    public function syncCrawlJob(
        WebIngestionJobEntity $job,
    ): WebIngestionJobEntity {
        return $this->crawls->synchronize($job);
    }

    /**
     * @param array<string,mixed> $metadata
     */
    public function scrapePage(
        WorkspaceEntity $workspace,
        string $url,
        array $metadata = [],
    ): WebIngestionScrapeResult {
        return $this->scrapes->scrape(
            $workspace,
            $url,
            $metadata,
        );
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    public function ingestScrapedPage(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        array $data,
        array $metadata,
        int $providerCredits,
        CreditCount $readCost,
        ?string $reservationId = null,
    ): array {
        return $this->imports->ingestScrapedPage(
            $folder,
            $user,
            $url,
            $data,
            $metadata,
            $providerCredits,
            $readCost,
            $reservationId,
        );
    }

    public function completeScrape(
        WebIngestionScrapeResult $scrape,
        WorkspaceEntity $workspace,
    ): void {
        $this->scrapes->complete($scrape, $workspace);
    }
}
