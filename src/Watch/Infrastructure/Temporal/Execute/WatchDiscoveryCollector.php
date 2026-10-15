<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use RuntimeException;
use Throwable;
use Watch\Application\Services\WatchSourceFactory;
use Watch\Application\Services\WatchQuotaPolicy;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Providers\WatchDiscoveryRequest;
use Watch\Domain\Providers\WatchProviderRegistryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;

final class WatchDiscoveryCollector
{
    public function __construct(
        private WatchStageContext $context,
        private WatchSourceRepositoryInterface $sources,
        private WatchProviderRegistryInterface $providers,
        private WatchQuotaPolicy $quotas,
    ) {
    }

    /**
     * @param array<string,mixed> $plan
     * @param list<array<string,mixed>> $urls
     * @return array{
     *   list<array<string,mixed>>,
     *   array<string,int>,
     *   list<array{stage:string,code:string,retryable:bool}>
     * }
     */
    public function collect(
        WatchEntity $watch,
        WatchRunEntity $run,
        array $plan,
        array $urls,
    ): array {
        try {
            return $this->callProvider($watch, $run, $plan, $urls);
        } catch (Throwable $error) {
            if ($urls === []) {
                throw new RuntimeException(
                    'No watch source is available after discovery failed.',
                    previous: $error,
                );
            }

            return [$urls, [], [[
                'stage' => WatchPipelineStage::DISCOVER,
                'code' => 'provider_discovery_failed',
                'retryable' => true,
            ]]];
        }
    }

    /**
     * @param array<string,mixed> $plan
     * @param list<array<string,mixed>> $urls
     * @return array{
     *   list<array<string,mixed>>,
     *   array<string,int>,
     *   list<array{stage:string,code:string,retryable:bool}>
     * }
     */
    private function callProvider(
        WatchEntity $watch,
        WatchRunEntity $run,
        array $plan,
        array $urls,
    ): array {
        $preferred = $watch->getConfig()['discovery_provider'] ?? null;
        $provider = $this->providers->discovery(
            is_string($preferred) ? $preferred : null,
        );
        $request = new WatchDiscoveryRequest(
            (string) $watch->getWorkspace()->getId(),
            (string) ($plan['topic'] ?? $watch->getName()),
            maxResults: min(
                $this->quotas->maxSourcesPerRun($watch),
                WatchDiscoveryRequest::MAX_RESULTS,
            ),
        );
        $maximumCredits = (float) $provider->maximumDiscoveryCredits(
            $request->maxResults,
        );
        $run->recordProviderAttempt($maximumCredits);
        $this->context->flushRuns();
        $result = $provider->discover($request);
        $factory = new WatchSourceFactory();
        $run->recordProviderAttempt(
            $maximumCredits,
            (float) $result->usage->credits,
        );
        $this->context->flushRuns();
        foreach ($result->sources as $source) {
            $urls[] = [
                'url' => $source->url,
                'reliability' => 0.5,
                'primary' => false,
                'discovered' => true,
                'title' => $source->title,
            ];
            if ($this->sources->findByValue($watch, $source->url) === null) {
                $this->sources->add($factory->url($watch, $source->url));
            }
        }

        return [$urls, [
            'provider_requests' => $result->usage->requests,
            'provider_credits' => $result->usage->credits,
            'provider_duration_ms' => $result->usage->durationMs,
        ], []];
    }
}
