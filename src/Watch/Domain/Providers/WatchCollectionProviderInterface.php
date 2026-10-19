<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

interface WatchCollectionProviderInterface
{
    public function name(): string;
    public function isConfigured(): bool;
    /**
     * Conservative provider-credit bound for one collection request.
     *
     * Returning a finite positive value is part of the billable provider
     * contract: a run is never admitted when its maximum cost is unknown.
     */
    public function maximumCollectionCredits(): int;
    public function collect(WatchCollectionRequest $request): WatchCollectionResult;
}
