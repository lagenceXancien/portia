<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

interface WatchDiscoveryProviderInterface
{
    public function name(): string;
    public function isConfigured(): bool;
    /** Conservative provider-credit bound for one discovery request. */
    public function maximumDiscoveryCredits(int $maxResults): int;
    public function discover(WatchDiscoveryRequest $request): WatchDiscoveryResult;
}
