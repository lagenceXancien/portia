<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

interface WatchProviderRegistryInterface
{
    public function discovery(?string $preferred = null): WatchDiscoveryProviderInterface;

    public function collection(): WatchCollectionProviderInterface;
}
