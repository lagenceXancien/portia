<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Embedding;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Embedding\VectorStoreInterface;
use Ai\Domain\ValueObjects\Embedding;
use Ai\Domain\ValueObjects\EmbeddingMap;
use Ai\Infrastructure\Services\VectorSearch;
use Easy\Container\Attributes\Inject;
use Override;
use Psr\SimpleCache\CacheInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateEmbeddingStorageInterface;
use Throwable;

class FileVectorStore implements VectorStoreInterface
{
    public const LOOKUP_KEY = 'file_vector_store';

    private const CACHE_PREFIX = 'embedding_';
    private const CACHE_TTL = 3600; // 1 hour

    public function __construct(
        private PrivateEmbeddingStorageInterface $storage,
        private CacheInterface $cache,
        private VectorSearch $vectorSearch,
        #[Inject('config.enable_caching')]
        private bool $enableCaching = false,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        // File vector store is always enabled
        return true;
    }

    #[Override]
    public function getName(): string
    {
        return 'File System (JSON)';
    }

    #[Override]
    public function upsert(
        Id $id,
        Embedding $embedding
    ): void {
        $path = $this->getPath($id);

        $dir = dirname($path);
        if (!$this->storage->directoryExists($dir)) {
            $this->storage->createDirectory($dir);
        }

        $this->storage->write($path, json_encode($embedding, JSON_THROW_ON_ERROR));

        // Cache the embedding for faster retrieval
        if ($this->enableCaching) {
            $cacheKey = $this->getCacheKey($id);
            $this->cache->set($cacheKey, $embedding, self::CACHE_TTL);
        }
    }

    #[Override]
    public function exists(
        Id $id
    ): bool {
        // Check cache first if enabled
        if ($this->enableCaching) {
            $cacheKey = $this->getCacheKey($id);
            if ($this->cache->has($cacheKey)) {
                return true;
            }
        }

        // Fallback to CDN check
        $path = $this->getPath($id);
        return $this->storage->fileExists($path);
    }

    #[Override]
    public function retrieve(
        Id $id
    ): Embedding {
        // Try cache first if enabled
        if ($this->enableCaching) {
            $cacheKey = $this->getCacheKey($id);
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        // Fallback to CDN
        if (!$this->exists($id)) {
            throw new \Exception('Embedding not found');
        }

        $path = $this->getPath($id);
        $content = $this->storage->read($path);
        $vectors = json_decode($content, true);

        $vectors = array_map(function ($vector) {
            return new EmbeddingMap($vector['content'], $vector['embedding']);
        }, $vectors);

        $embedding = new Embedding(...array_values($vectors));

        // Cache the result if caching is enabled
        if ($this->enableCaching) {
            $cacheKey = $this->getCacheKey($id);
            $this->cache->set($cacheKey, $embedding, self::CACHE_TTL);
        }

        return $embedding;
    }

    #[Override]
    public function remove(
        Id $id
    ): void {
        $path = $this->getPath($id);

        if ($this->storage->fileExists($path)) {
            $this->storage->delete($path);
        }

        // Remove from cache if enabled
        if ($this->enableCaching) {
            $cacheKey = $this->getCacheKey($id);
            $this->cache->delete($cacheKey);
        }
    }

    #[Override]
    public function search(
        array $vector,
        VectorSearchContextInterface $context,
        int $limit = 5,
    ): array {
        $embeddings = [];

        foreach ($context->getDatasetIds() as $id) {
            try {
                $path = $this->getPath($id);
                if ($this->storage->fileExists($path)) {
                    $content = $this->storage->read($path);
                    $vectors = json_decode($content, true);
                    if ($vectors) {
                        $embeddings[] = $vectors;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $this->vectorSearch->searchVectors($vector, $embeddings, $limit);
    }

    private function getPath(Id $id): string
    {
        return $id->getValue() . '.json';
    }

    private function getCacheKey(Id $id): string
    {
        return self::CACHE_PREFIX . $id->getValue();
    }
}
