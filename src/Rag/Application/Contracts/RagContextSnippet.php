<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

final readonly class RagContextSnippet
{
    /** @param list<int> $pages */
    public function __construct(
        public string $content,
        public float $score,
        public string $providerFileId,
        public array $metadata,
        public array $pages = [],
    ) {
    }
}
