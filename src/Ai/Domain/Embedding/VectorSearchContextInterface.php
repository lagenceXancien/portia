<?php

declare(strict_types=1);

namespace Ai\Domain\Embedding;

use Shared\Domain\ValueObjects\Id;

/**
 * Describes the scope for vector similarity search 
 * (embeddings keyed by {@see Id}).
 */
interface VectorSearchContextInterface
{
    /**
     * Namespace for per-context vector store collections 
     * (e.g. assistant_{uuid}, chatbot_{uuid}).
     */
    public function getSearchNamespace(): string;

    /**
     * IDs whose embedding documents participate in this search 
     * (data units or conversation files).
     *
     * @return iterable<Id>
     */
    public function getDatasetIds(): iterable;
}
