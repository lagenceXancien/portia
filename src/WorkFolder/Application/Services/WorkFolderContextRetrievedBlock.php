<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use WorkFolder\Domain\Entities\WorkFolderContextBlockEntity;

final class WorkFolderContextRetrievedBlock
{
    public function __construct(
        public readonly WorkFolderContextBlockEntity $block,
        public readonly float $score,
        public readonly ?float $semanticScore = null,
        public readonly float $lexicalScore = 0.0,
        public readonly array $reasons = [],
    ) {
    }
}
