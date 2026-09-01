<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class WorkFolderContextBlockVectorContext implements VectorSearchContextInterface
{
    /**
     * @param iterable<Id> $ids
     */
    public function __construct(
        private WorkFolderEntity $folder,
        private iterable $ids,
    ) {
    }

    public function getSearchNamespace(): string
    {
        return 'work_folder_' . (string) $this->folder->getId();
    }

    public function getDatasetIds(): iterable
    {
        yield from $this->ids;
    }
}
