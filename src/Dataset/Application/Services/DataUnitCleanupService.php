<?php

declare(strict_types=1);

namespace Dataset\Application\Services;

use Ai\Domain\Embedding\VectorStoreInterface;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use File\Infrastructure\FileService;
use Throwable;

class DataUnitCleanupService
{
    public function __construct(
        private DataUnitRepositoryInterface $repo,
        private VectorStoreInterface $store,
        private FileService $files,
    ) {
    }

    public function remove(AbstractDataUnitEntity $unit): void
    {
        if ($unit instanceof FileUnitEntity) {
            $this->removeFile($unit);
        }

        $this->removeEmbedding($unit);
        $this->repo->remove($unit);
    }

    private function removeFile(FileUnitEntity $unit): void
    {
        try {
            $this->files->delete($unit->getFile());
        } catch (Throwable) {
            // The data unit should still be removable even if the file is gone.
        }
    }

    private function removeEmbedding(AbstractDataUnitEntity $unit): void
    {
        try {
            $this->store->remove($unit->getId());
        } catch (Throwable) {
            // The embedding may already be absent; treat removal as best effort.
        }
    }
}
