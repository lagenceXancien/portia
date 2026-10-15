<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Storage;

use InvalidArgumentException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Visibility;
use Watch\Domain\Services\EvidenceStorageInterface;

final class FlysystemEvidenceStorage implements EvidenceStorageInterface
{
    private string $prefix;

    public function __construct(
        private FilesystemOperator $storage,
        string $prefix = 'watch-evidence',
        private EvidenceVisibilityMode $visibilityMode = EvidenceVisibilityMode::EXPLICIT_PRIVATE,
    ) {
        $prefix = trim(str_replace('\\', '/', $prefix), '/');
        if (str_contains($prefix, '..') || ($prefix !== '' && !preg_match('#^[a-zA-Z0-9/_\-.]+$#', $prefix))) {
            throw new InvalidArgumentException('Invalid evidence storage prefix.');
        }
        $this->prefix = $prefix;
    }

    public function put(string $key, string $contents, array $metadata = []): void
    {
        $options = $this->visibilityMode === EvidenceVisibilityMode::EXPLICIT_PRIVATE
            ? ['visibility' => Visibility::PRIVATE]
            : [];
        if ($metadata !== []) {
            $options['Metadata'] = $metadata;
        }
        $this->storage->write($this->path($key), $contents, $options);
    }

    public function read(string $key): string
    {
        return $this->storage->read($this->path($key));
    }

    public function delete(string $key): void
    {
        $path = $this->path($key);
        if ($this->storage->fileExists($path)) {
            $this->storage->delete($path);
        }
    }

    public function deletePrefix(string $prefix): void
    {
        $this->storage->deleteDirectory($this->path($prefix));
    }

    public function exists(string $key): bool
    {
        return $this->storage->fileExists($this->path($key));
    }

    private function path(string $key): string
    {
        $key = trim(str_replace('\\', '/', $key), '/');
        if ($key === '' || str_contains($key, '..') || !preg_match('#^[a-zA-Z0-9/_\-.]+$#', $key)) {
            throw new InvalidArgumentException('Invalid evidence storage key.');
        }
        return ($this->prefix !== '' ? $this->prefix . '/' : '') . $key;
    }
}
