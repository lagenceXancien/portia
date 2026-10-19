<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use InvalidArgumentException;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Providers\WatchDiscoveryRequest;
use Watch\Domain\Providers\WatchProviderRegistryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Infrastructure\Providers\WatchProviderException;

final readonly class WatchRunCreditEstimator implements WatchRunCreditEstimatorInterface
{
    private const MAX_ACTIVITY_ATTEMPTS = 5;

    public function __construct(
        private WatchSourceRepositoryInterface $sources,
        private WatchProviderRegistryInterface $providers,
        private WatchQuotaPolicy $quotas,
    ) {
    }

    public function estimateMaximumCredits(WatchEntity $watch): float
    {
        try {
            $maxSources = $this->quotas->maxSourcesPerRun($watch);
            $collectionBound = $this->finiteBound(
                $this->providers->collection()->maximumCollectionCredits(),
            );
            if ($watch->getMode() === WatchMode::URL) {
                $sourceCount = min(
                    $maxSources,
                    $this->sources->countActiveCollectableSourcesByWatch($watch),
                );
                return $sourceCount * $collectionBound * self::MAX_ACTIVITY_ATTEMPTS;
            }

            $preferred = $watch->getConfig()['discovery_provider'] ?? null;
            $discoveryLimit = min($maxSources, WatchDiscoveryRequest::MAX_RESULTS);
            $discoveryBound = $this->finiteBound(
                $this->providers->discovery(is_string($preferred) ? $preferred : null)
                    ->maximumDiscoveryCredits($discoveryLimit),
            );

            // TOPIC and HYBRID may discover a full run worth of URLs before
            // collecting them, so reserve the complete upper bound.
            return ($discoveryBound + ($maxSources * $collectionBound)) * self::MAX_ACTIVITY_ATTEMPTS;
        } catch (WatchProviderException | InvalidArgumentException $error) {
            throw new WatchInvalidConfigurationException($error);
        }
    }

    private function finiteBound(int $credits): int
    {
        if ($credits <= 0) {
            throw new InvalidArgumentException('Provider credit bounds must be positive.');
        }
        return $credits;
    }
}
