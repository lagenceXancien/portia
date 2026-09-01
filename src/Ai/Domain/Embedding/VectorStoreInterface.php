<?php

declare(strict_types=1);

namespace Ai\Domain\Embedding;

use Ai\Domain\ValueObjects\Embedding;
use Shared\Domain\ValueObjects\Id;

interface VectorStoreInterface
{
    public function isEnabled(): bool;
    public function getName(): string;

    /**
     * Upsert a vector into the vector store
     * 
     * @param Id $id The ID of the vector
     * @param Embedding $embedding The vector to upsert
     */
    public function upsert(Id $id, Embedding $embedding): void;

    /**
     * Check if a vector exists in the vector store
     * 
     * @param Id $id The ID of the vector
     * @return bool True if the vector exists, false otherwise
     */
    public function exists(Id $id): bool;

    /**
     * Retrieve a vector from the vector store
     * 
     * @param Id $id The ID of the vector
     * @return Embedding The vector
     */
    public function retrieve(Id $id): Embedding;

    /**
     * Remove a vector from the vector store
     * 
     * @param Id $id The ID of the vector
     */
    public function remove(Id $id): void;

    /**
     * Search for similar vectors within a context
     *
     * @param array<float> $vector The search vector
     * @param VectorSearchContextInterface $context The search scope
     * @param int $limit Maximum number of results
     * @return array<array{content: string, similarity: float}> Search results
     */
    public function search(
        array $vector,
        VectorSearchContextInterface $context,
        int $limit = 5
    ): array;
}
