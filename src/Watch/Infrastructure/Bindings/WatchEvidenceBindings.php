<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Watch\Domain\Services\EvidenceStorageInterface;
use Watch\Infrastructure\Storage\WatchEvidenceStorageFactory;

final class WatchEvidenceBindings implements WatchBindingRegistrarInterface
{
    public function register(Application $app): void
    {
        $storage = $app->make(PrivateStorageInterface::class);
        $app->set(
            EvidenceStorageInterface::class,
            (new WatchEvidenceStorageFactory($storage))->create(),
        );
    }
}
