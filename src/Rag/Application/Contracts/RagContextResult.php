<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

final readonly class RagContextResult
{
    /** @param list<RagContextSnippet> $snippets */
    public function __construct(
        public array $snippets,
        public int $promptTokens = 0,
        public string $requestId = '',
    ) {
    }
}
