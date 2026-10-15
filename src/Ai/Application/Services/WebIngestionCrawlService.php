<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;
use Throwable;

final class WebIngestionCrawlService
{
    public function __construct(
        private WebResearchProviderInterface $provider,
        private WebIngestionBillingService $billing,
        private WebIngestionCrawlLaunchService $launch,
        private WebIngestionSyncLeaseService $syncLeases,
        private WebIngestionImportService $imports,
    ) {
    }

    public function synchronize(
        WebIngestionJobEntity $job,
    ): WebIngestionJobEntity {
        if (!$this->shouldSynchronize($job)) {
            return $job;
        }

        $lease = $this->syncLeases->acquire($job);
        if ($lease === null) {
            return $job;
        }

        try {
            $this->synchronizeOwned($job, $lease);
        } catch (
            WebIngestionLeaseLostException
            | WebIngestionProviderCallClaimedException
        ) {
            // Another poller owns the durable lease/provider claim. The stale
            // worker must not mutate status or progress.
        } catch (InsufficientCreditsException) {
            $this->publishCreditBlock($job, $lease);
        } catch (Throwable $error) {
            $this->publishFailure($job, $lease, $error);
        } finally {
            $this->syncLeases->release($job, $lease);
        }

        return $job;
    }

    private function shouldSynchronize(
        WebIngestionJobEntity $job,
    ): bool {
        return !$job->isFinished()
            && (
                $job->isLaunching()
                || $job->getProviderJobId() !== null
            );
    }

    private function synchronizeOwned(
        WebIngestionJobEntity $job,
        string $lease,
    ): void {
        if ($job->isLaunching() && !$job->getProviderJobId()) {
            $this->launch->complete($job);
            $this->syncLeases->persistRecoveredLaunch($job, $lease);
            $this->launch->clear($job);
        }
        if ($job->getProviderJobId() !== null) {
            $this->synchronizeProviderJob($job, $lease);
        }
    }

    private function publishCreditBlock(
        WebIngestionJobEntity $job,
        string $lease,
    ): void {
        $this->publishOrLoseLease(
            $job,
            $lease,
            WebIngestionJobEntity::STATUS_BLOCKED_CREDITS,
            $job->getCreditsUsed(),
            [
                'error_code' => 'insufficient_credits',
                'blocked_operation' => 'crawl_embedding',
                'blocked_at' => date(DATE_ATOM),
            ],
        );
    }

    private function publishFailure(
        WebIngestionJobEntity $job,
        string $lease,
        Throwable $error,
    ): void {
        if ($job->isFinished()) {
            $this->publishOrLoseLease(
                $job,
                $lease,
                WebIngestionJobEntity::STATUS_FAILED,
                $job->getCreditsUsed(),
            );
            return;
        }
        if ($job->isLaunching()) {
            return;
        }

        $failed = $this->launch->isDefinitiveRejection($error);
        $this->publishOrLoseLease(
            $job,
            $lease,
            $failed
                ? WebIngestionJobEntity::STATUS_FAILED
                : WebIngestionJobEntity::STATUS_RUNNING,
            $job->getCreditsUsed(),
            $failed
                ? $this->definitiveFailureMetadata()
                : $this->retryMetadata(),
        );
    }

    /**
     * @return array<string,string>
     */
    private function definitiveFailureMetadata(): array
    {
        return [
            'last_error' => 'Web crawl synchronization failed.',
            'error_code' => 'provider_rejected',
            'failed_at' => date(DATE_ATOM),
        ];
    }

    /**
     * @return array<string,string>
     */
    private function retryMetadata(): array
    {
        return [
            'last_error' => 'Web crawl synchronization will be retried.',
            'error_code' => 'synchronization_retryable',
            'retry_at' => date(DATE_ATOM, time() + 60),
        ];
    }

    private function synchronizeProviderJob(
        WebIngestionJobEntity $job,
        string $lease,
    ): void {
        $response = $this->provider->crawlStatus(
            (string) $job->getProviderJobId(),
        );
        $status = (string) ($response->payload['status'] ?? '');
        if (!$this->isComplete($status)) {
            $this->publishOrLoseLease(
                $job,
                $lease,
                WebIngestionJobEntity::STATUS_RUNNING,
                $response->creditsUsed,
            );
            return;
        }

        // Provider usage is final now. Release the conservative crawl delta
        // before reserving page embeddings, otherwise the crawl's maximum
        // bound can falsely exhaust the workspace for its own imports.
        $crawlModel = new Model('web_research');
        $this->billing->settle(
            $job->getCreditReservationId(),
            $job->getWorkspace(),
            $this->billing->calculate(
                max(0, $response->creditsUsed),
                $crawlModel,
            ),
            $crawlModel,
        );

        $pages = $this->pages($response->payload);
        $cursor = (int) ($job->getMetadata()['ingested'] ?? 0);
        $slice = array_slice(
            $pages,
            $cursor,
            WebIngestionImportService::MAX_URLS_PER_IMPORT,
        );
        $results = $this->imports->importCrawlPages(
            $job,
            $slice,
            fn(): bool => $this->syncLeases->renew($job, $lease),
        );
        $cursor += count($slice);
        $imported = (int) (
            $job->getMetadata()['imported_count']
            ?? 0
        );
        foreach ($results as $result) {
            $imported += ($result['status'] ?? null) === 'created' ? 1 : 0;
        }
        $this->completeProgress(
            $job,
            $lease,
            $cursor,
            $imported,
            count($pages),
            $response->creditsUsed,
        );
    }

    private function isComplete(string $status): bool
    {
        return in_array(
            $status,
            ['completed', 'done', 'finished'],
            true,
        );
    }

    private function completeProgress(
        WebIngestionJobEntity $job,
        string $lease,
        int $cursor,
        int $imported,
        int $total,
        int $providerCredits,
    ): void {
        $progress = [
            'ingested' => $cursor,
            'total' => $total,
            'imported_count' => $imported,
        ];

        if ($cursor < $total) {
            $this->publishOrLoseLease(
                $job,
                $lease,
                WebIngestionJobEntity::STATUS_RUNNING,
                $providerCredits,
                $progress,
            );
            return;
        }

        $this->publishOrLoseLease(
            $job,
            $lease,
            WebIngestionJobEntity::STATUS_COMPLETED,
            $providerCredits,
            [
                ...$progress,
                'completed_at' => date(DATE_ATOM),
            ],
        );
    }

    /**
     * @param array<string,mixed> $metadata
     */
    private function publishOrLoseLease(
        WebIngestionJobEntity $job,
        string $lease,
        string $status,
        int $providerCredits,
        array $metadata = [],
    ): void {
        if (
            !$this->syncLeases->publish(
                $job,
                $lease,
                $status,
                $providerCredits,
                $metadata,
            )
        ) {
            throw new WebIngestionLeaseLostException(
                'Web ingestion synchronization lease was lost.',
            );
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return list<array<string,mixed>>
     */
    private function pages(array $payload): array
    {
        $pages = $payload['data'] ?? [];
        if (
            is_array($pages)
            && isset($pages['pages'])
            && is_array($pages['pages'])
        ) {
            $pages = $pages['pages'];
        }

        return is_array($pages)
            ? array_values(array_filter($pages, 'is_array'))
            : [];
    }
}
