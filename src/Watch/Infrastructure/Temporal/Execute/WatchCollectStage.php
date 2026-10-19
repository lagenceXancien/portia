<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use RuntimeException;
use Throwable;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Providers\WatchCollectionRequest;
use Watch\Domain\Providers\WatchProviderRegistryInterface;
use Watch\Domain\Providers\WatchProviderUsage;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\Services\EvidenceStorageInterface;
use Watch\Infrastructure\Providers\ProviderCircuitOpenException;
use Watch\Infrastructure\Providers\WatchProviderAccountEmptyException;

final class WatchCollectStage
{
    public function __construct(
        private WatchStageContext $context,
        private WatchSourceRepositoryInterface $sources,
        private WatchProviderRegistryInterface $providers,
        private EvidenceStorageInterface $evidence,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        [$watch, $run] = $this->context->entities($state);
        $manifest = $this->context->artifact(
            $state,
            WatchPipelineStage::DISCOVER,
        );
        $rows = $this->context->rows($manifest['urls'] ?? []);
        $items = [];
        $usage = [
            'provider_requests' => 0,
            'provider_credits' => 0,
            'provider_duration_ms' => 0,
        ];
        $errors = [];
        $accountEmpty = 0;
        $maximumCredits = (float) $this->providers
            ->collection()
            ->maximumCollectionCredits();
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            if ($url === '') {
                continue;
            }
            try {
                [$item, $itemUsage] = $this->collectUrl(
                    $watch,
                    $run,
                    $state,
                    $row,
                    $maximumCredits,
                );
                $items[] = $item;
                $usage = $this->mergeUsage($usage, $itemUsage);
            } catch (Throwable $error) {
                // La cause ne quittait pas ce bloc : il a fallu rejouer la collecte pour la trouver (24/09).
                error_log(sprintf('watch collect %s: %s: %s', $url, $error::class, $error->getMessage()));
                $accountEmpty += self::accountEmpty($error) ? 1 : 0;
                $errors[] = [
                    'stage' => WatchPipelineStage::COLLECT,
                    'code' => 'provider_collection_failed',
                    'retryable' => true,
                ];
                $this->sources->findByValue($watch, $url)?->markError();
            }
        }
        if ($items === [] && $rows !== []) {
            // 04/10: Firecrawl's account was empty; the step was retried three times a day for nothing.
            if ($accountEmpty > 0) {
                throw new WatchProviderAccountEmptyException('The collection provider account is empty.');
            }
            throw new RuntimeException('No watch source could be collected.');
        }
        $run->progress(WatchPipelineStage::COLLECT, collected: count($items));
        $this->context->flushRuns();

        return $this->context->complete(
            $state,
            WatchPipelineStage::COLLECT,
            ['items' => $items],
            ['collected' => count($items)],
            $usage,
            $errors,
        );
    }

    /**
     * @param array<string,mixed> $row
     * @return array{array<string,mixed>,array<string,int>}
     */
    private function collectUrl(
        WatchEntity $watch,
        WatchRunEntity $run,
        WatchStageState $state,
        array $row,
        float $maximumCredits,
    ): array {
        $request = new WatchCollectionRequest(
            (string) $watch->getWorkspace()->getId(),
            (string) $row['url'],
        );
        $run->recordProviderAttempt($maximumCredits);
        $this->context->flushRuns();
        try {
            $result = $this->providers->collection()->collect($request);
        } catch (Throwable $error) {
            // A refusal (empty account, open circuit, rejected request) spent nothing: give the reservation back.
            if (self::spentNothing($error)) {
                $run->recordProviderAttempt($maximumCredits, 0.0);
                $this->context->flushRuns();
            }
            throw $error;
        }
        $run->recordProviderAttempt(
            $maximumCredits,
            (float) $result->usage->credits,
        );
        $this->context->flushRuns();
        $page = $result->page;
        $rawHash = hash('sha256', $page->content);
        $evidenceReference = sprintf(
            'watch/%s/%s/%s.raw',
            $state->watchId,
            $state->runId,
            $rawHash,
        );
        if (!$this->evidence->exists($evidenceReference)) {
            $this->evidence->put($evidenceReference, $page->content, [
                'content_type' => $page->contentType,
                'content_hash' => $rawHash,
            ]);
        }
        $this->sources
            ->findByValue($watch, $page->url)
            ?->markFetched($rawHash);

        return [[
            'url' => $page->url,
            'title' => $page->title,
            'published_at' => $page->publishedAt,
            'metadata' => $page->metadata,
            'content_type' => $page->contentType,
            'evidence_ref' => $evidenceReference,
            'reliability' => (float) ($row['reliability'] ?? 0.5),
            'primary' => ($row['primary'] ?? false) === true,
        ], $this->providerUsage($result->usage)];
    }

    private static function accountEmpty(Throwable $error): bool
    {
        return $error instanceof WebResearchRequestException && $error->getCode() === 402;
    }

    private static function spentNothing(Throwable $error): bool
    {
        if ($error instanceof ProviderCircuitOpenException) {
            return true;
        }
        $status = $error instanceof WebResearchRequestException ? $error->getCode() : 0;

        return $status >= 400 && $status < 500 && $status !== 408;
    }

    /** @return array<string,int> */
    private function providerUsage(WatchProviderUsage $usage): array
    {
        return [
            'provider_requests' => $usage->requests,
            'provider_credits' => $usage->credits,
            'provider_duration_ms' => $usage->durationMs,
        ];
    }

    /**
     * @param array<string,int> $total
     * @param array<string,int> $increment
     * @return array<string,int>
     */
    private function mergeUsage(array $total, array $increment): array
    {
        foreach ($increment as $key => $value) {
            $total[$key] = ($total[$key] ?? 0) + $value;
        }

        return $total;
    }
}
