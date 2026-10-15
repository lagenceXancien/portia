<?php

declare(strict_types=1);

namespace Plugin\Infrastructure;

use Easy\Container\Attributes\Inject;
use JsonException;
use Psr\Cache\CacheItemPoolInterface;

final class ThemePreviewResolver
{
    private const MAX_IDENTIFIER_LENGTH = 191;

    public function __construct(
        #[Inject('config.dirs.extensions')]
        private string $extensionsDir,
        private ?CacheItemPoolInterface $cache = null,
    ) {
    }

    /**
     * Resolve a registered theme identifier to its canonical directory.
     *
     * Free-form paths are deliberately unsupported. A previewable theme must
     * be a Composer-style vendor/package identifier whose manifest registers
     * the same name and the avatawork-theme type.
     */
    public function resolve(string $identifier): ?string
    {
        if (!$this->isValidIdentifier($identifier)) {
            return null;
        }

        $cacheKey = 'themes.discovery.' . sha1($identifier);
        $cached = $this->cache?->getItem($cacheKey);
        if ($cached?->isHit()) {
            $value = $cached->get();
            return is_string($value) && $value !== '' ? $value : null;
        }

        $root = realpath($this->extensionsDir);
        if ($root === false || !is_dir($root)) {
            return null;
        }

        $relativePath = str_replace('/', DIRECTORY_SEPARATOR, $identifier);
        $candidate = realpath($root . DIRECTORY_SEPARATOR . $relativePath);

        if (
            $candidate === false
            || !is_dir($candidate)
            || !$this->isInside($candidate, $root)
        ) {
            return null;
        }

        $manifest = realpath($candidate . DIRECTORY_SEPARATOR . 'composer.json');
        if (
            $manifest === false
            || !is_file($manifest)
            || !$this->isInside($manifest, $candidate)
            || filesize($manifest) > 262_144
        ) {
            return null;
        }

        $contents = file_get_contents($manifest);
        if ($contents === false) {
            return null;
        }

        try {
            $metadata = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($metadata)) {
            return null;
        }

        $resolved = ($metadata['name'] ?? null) === $identifier
            && ($metadata['type'] ?? null) === 'avatawork-theme'
            && isset($metadata['require']['avatawork/composer'])
                ? $candidate
                : null;

        if ($cached !== null) {
            $cached->set($resolved ?? false);
            $this->cache?->save($cached);
        }

        return $resolved;
    }

    private function isValidIdentifier(string $identifier): bool
    {
        if (
            $identifier === ''
            || strlen($identifier) > self::MAX_IDENTIFIER_LENGTH
        ) {
            return false;
        }

        $segment = '[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?';

        return preg_match('~\\A' . $segment . '/' . $segment . '\\z~D', $identifier) === 1;
    }

    private function isInside(string $path, string $root): bool
    {
        $path = str_replace('\\', '/', rtrim($path, '/\\'));
        $root = str_replace('\\', '/', rtrim($root, '/\\'));

        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $root = strtolower($root);
        }

        return $path !== $root && str_starts_with($path, $root . '/');
    }
}
