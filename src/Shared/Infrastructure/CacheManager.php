<?php

declare(strict_types=1);

namespace Shared\Infrastructure;

use Easy\Container\Attributes\Inject;
use Psr\Cache\CacheItemPoolInterface;
use Psr\SimpleCache\CacheInterface;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class CacheManager
{
    public function __construct(
        private CacheItemPoolInterface $cacheItemPool,
        private CacheInterface $cache,
        #[Inject('config.dirs.cache')]
        private string $cacheDir,
        private SafeFileRemover $files,
    ) {
    }

    public function clearCache(): void
    {
        $this->cacheItemPool->clear();
        $this->cache->clear();
        $this->clearCacheDir();
    }

    private function clearCacheDir(): void
    {
        $this->files->clearDirectory($this->cacheDir, FileRemovalPurpose::CACHE, ['.gitkeep']);
    }
}
