<?php

declare(strict_types=1);

namespace Ai\Domain\Embedding;

interface EmbeddingContextInterface
{
    public function getEmbeddingNamespace(): string;
}
