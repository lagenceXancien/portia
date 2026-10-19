<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Billing\Domain\ValueObjects\CreditCount;
use Dataset\Domain\Entities\LinkUnitEntity;
use Psr\Log\LoggerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WebIngestionImportService
{
    public const MAX_URLS_PER_IMPORT = 25;

    private const IMPORT_TIME_BUDGET_SECONDS = 75.0;

    public function __construct(
        private WebIngestionScrapeService $scrapes,
        private WebIngestionPageService $pages,
        private WebIngestionSourceService $sources,
        private ?LoggerInterface $logger = null,
    ) {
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
        $queue = array_slice($urls, 0, self::MAX_URLS_PER_IMPORT);
        $skipped = array_slice($urls, self::MAX_URLS_PER_IMPORT);
        $linkedSources = $this->sources->linkedSources($folder);
        $startedAt = microtime(true);
        $results = [];
        $skipErrorCode = 'deferred';

        foreach ($queue as $index => $url) {
            if ($this->timeBudgetExceeded($index, $startedAt)) {
                $skipped = [...array_slice($queue, $index), ...$skipped];
                break;
            }

            try {
                $results[] = $this->scrapeAndIngest(
                    $folder,
                    $user,
                    (string) $url,
                    $metadata,
                    $linkedSources,
                );
            } catch (InsufficientCreditsException) {
                $skipErrorCode = 'insufficient_credits';
                $skipped = [...array_slice($queue, $index), ...$skipped];
                break;
            } catch (WebResearchRequestException $exception) {
                $results[] = $this->providerFailure(
                    (string) $url,
                    $exception,
                );
            }
        }

        $this->appendSkipped($results, $skipped, $skipErrorCode);
        $this->sources->flush();

        return $results;
    }

    /**
     * @param array<string,mixed> $metadata
     */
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
        $linkedSources = $this->sources->linkedSources($folder);

        $result = $this->pages->ingestWithSettledReadCharge(
            $folder,
            $user,
            $url,
            $data,
            $metadata,
            $providerCredits,
            $readCost,
            $linkedSources,
        );
        $this->scrapes->clear($reservationId, $folder->getWorkspace());

        return $result;
    }

    /**
     * @param list<array<string,mixed>> $pages
     * @return array<int,array<string,mixed>>
     */
    public function importCrawlPages(
        WebIngestionJobEntity $job,
        array $pages,
        ?callable $leaseHeartbeat = null,
    ): array {
        $linkedSources = $this->sources->linkedSources($job->getFolder());
        $results = [];

        try {
            foreach ($pages as $page) {
                if ($leaseHeartbeat !== null && !$leaseHeartbeat()) {
                    throw new WebIngestionLeaseLostException(
                        'Web ingestion synchronization lease was lost.',
                    );
                }

                $result = $this->importCrawlPage(
                    $job,
                    $page,
                    $linkedSources,
                );
                if ($result !== null) {
                    $results[] = $result;
                }
                // The provider and vector-store calls can outlive the lease.
                // Fence again before publishing progress on the managed job.
                if ($leaseHeartbeat !== null && !$leaseHeartbeat()) {
                    throw new WebIngestionLeaseLostException(
                        'Web ingestion synchronization lease was lost.',
                    );
                }
            }
        } catch (Throwable $error) {
            $this->sources->flush();
            throw $error;
        }

        $this->sources->flush();

        return $results;
    }

    /**
     * @param array<string,mixed> $metadata
     * @param array<string,array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * }> $linkedSources
     * @return array<string,mixed>
     */
    private function scrapeAndIngest(
        WorkFolderEntity $folder,
        UserEntity $user,
        string $url,
        array $metadata,
        array &$linkedSources,
    ): array {
        $scrape = $this->scrapes->scrape(
            $folder->getWorkspace(),
            $url,
            $metadata,
        );

        $result = $this->pages->ingestWithSettledReadCharge(
            $folder,
            $user,
            $url,
            $scrape->response->data(),
            [
                ...$metadata,
                'provider_job_id' => $scrape->response->id,
                'embedding_correlation' => $scrape->correlationId,
            ],
            $scrape->response->creditsUsed,
            $scrape->readCost,
            $linkedSources,
        );
        $this->scrapes->complete(
            $scrape,
            $folder->getWorkspace(),
        );

        return $result;
    }

    /**
     * @param array<string,mixed> $page
     * @param array<string,array{
     *   source:LinkUnitEntity,
     *   link:WorkFolderLinkEntity
     * }> $linkedSources
     * @return null|array<string,mixed>
     */
    private function importCrawlPage(
        WebIngestionJobEntity $job,
        array $page,
        array &$linkedSources,
    ): ?array {
        $url = (string) (
            $page['metadata']['sourceURL']
            ?? $page['url']
            ?? ''
        );
        if ($url === '') {
            return null;
        }

        return $this->pages->ingestWithoutReadCharge(
            $job->getFolder(),
            $job->getUser(),
            $url,
            $page,
            [
                'origin' => 'site_crawl',
                'provider_job_id' => $job->getProviderJobId(),
            ],
            $linkedSources,
        );
    }

    /**
     * @return array<string,mixed>
     */
    /**
     * @return array<string,mixed>
     */
    private function providerFailure(
        string $url,
        WebResearchRequestException $exception,
    ): array {
        $correlationId = hash('sha256', 'web_provider_error:' . $url);
        $this->logger?->warning('web_ingestion.provider_error', [
            'correlation_id' => $correlationId,
            'exception_class' => $exception::class,
        ]);

        return [
            'url' => $url,
            'status' => 'failed',
            'error' => 'The Web provider request failed.',
            'error_code' => 'provider_error',
            'correlation_id' => $correlationId,
            'credits_used' => 0,
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $results
     * @param list<string> $skipped
     */
    private function appendSkipped(
        array &$results,
        array $skipped,
        string $errorCode,
    ): void {
        foreach ($skipped as $url) {
            $results[] = [
                'url' => (string) $url,
                'status' => 'skipped',
                'error_code' => $errorCode,
                'credits_used' => 0,
            ];
        }
    }

    private function timeBudgetExceeded(int $index, float $startedAt): bool
    {
        return $index > 0
            && (microtime(true) - $startedAt)
                >= self::IMPORT_TIME_BUDGET_SECONDS;
    }
}
