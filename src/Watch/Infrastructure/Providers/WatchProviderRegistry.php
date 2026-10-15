<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Providers;

use Watch\Domain\Providers\WatchCollectionProviderInterface;
use Watch\Domain\Providers\WatchDiscoveryProviderInterface;
use Watch\Domain\Providers\WatchProviderRegistryInterface;

final class WatchProviderRegistry implements WatchProviderRegistryInterface
{
    public function __construct(
        private SerperWatchDiscoveryProvider $serper,
        private FirecrawlWatchProvider $firecrawl,
    ) {
    }

    public function discovery(?string $preferred = null): WatchDiscoveryProviderInterface
    {
        $preferred = strtolower(trim((string) $preferred));
        if ($preferred === 'firecrawl' && $this->firecrawl->isConfigured()) {
            return $this->firecrawl;
        }
        if ($this->serper->isConfigured()) {
            return $this->serper;
        }
        if ($this->firecrawl->isConfigured()) {
            return $this->firecrawl;
        }
        throw new WatchProviderException('No watch discovery provider is configured.');
    }

    public function collection(): WatchCollectionProviderInterface
    {
        if (!$this->firecrawl->isConfigured()) {
            throw new WatchProviderException('No watch collection provider is configured.');
        }
        return $this->firecrawl;
    }
}
