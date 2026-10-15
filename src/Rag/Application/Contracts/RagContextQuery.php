<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

use DomainException;

final readonly class RagContextQuery
{
    public function __construct(
        public string $query,
        public RagRetrievalScope $scope,
        public int $topK = 16,
        public int $snippetSize = 2048,
    ) {
        if (
            trim($query) === ''
            || $topK < 1
            || $topK > 64
            || $snippetSize < 512
            || $snippetSize > 8192
        ) {
            throw new DomainException('Managed RAG context query is invalid.');
        }
    }
}
