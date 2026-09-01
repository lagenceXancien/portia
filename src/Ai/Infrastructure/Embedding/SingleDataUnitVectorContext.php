<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Embedding;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Shared\Domain\ValueObjects\Id;

class SingleDataUnitVectorContext implements VectorSearchContextInterface
{
    public function __construct(
        private Id $dataUnitId
    ) {
    }

    public function getSearchNamespace(): string
    {
        return 'data_unit_' . $this->dataUnitId->getValue();
    }

    public function getDatasetIds(): iterable
    {
        return [$this->dataUnitId];
    }
}
