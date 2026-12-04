<?php

declare(strict_types=1);

namespace Plugin\Infrastructure;

use ArrayIterator;
use DirectoryIterator;
use Iterator;
use Psr\Cache\CacheItemPoolInterface;
use UnexpectedValueException;
use ValueError;

class PluginFinder
{
    public function __construct(
        private ?CacheItemPoolInterface $cache = null,
    ) {
    }

    /**
     * Find all plugins in the given directory sorted by creation time.
     *
     * @param string $dir The directory to search for plugins.
     * @return Iterator<int,string>
     */
    public function findPlugins(string $dir): Iterator
    {
        $cacheKey = 'plugins.discovery.' . sha1($dir);
        $cached = $this->cache?->getItem($cacheKey);
        if ($cached?->isHit() && is_array($cached->get())) {
            return new ArrayIterator($cached->get());
        }

        $pluginDirs = [];

        try {
            $di = new DirectoryIterator($dir);
        } catch (UnexpectedValueException | ValueError $th) {
            return new ArrayIterator();
        }

        foreach ($di as $vendor) {
            if ($vendor->isDir() && !$vendor->isDot()) {
                $iterator = new DirectoryIterator($vendor->getPathname());

                foreach ($iterator as $package) {
                    $composerJsonFile = $package->getPathname()
                        . '/composer.json';

                    if (file_exists($composerJsonFile)) {
                        $pluginDirs[] = $package->getPathname();
                    }
                }
            }
        }

        // ArrayIterator::uasort() is deprecated since PHP 8.6: the list is sorted as an array.
        uasort(
            $pluginDirs,
            fn (string $a, string $b): int =>
            filectime($b) <=> filectime($a)
        );

        if ($cached !== null) {
            $cached->set(array_values($pluginDirs));
            $this->cache?->save($cached);
        }

        return new ArrayIterator($pluginDirs);
    }
}
