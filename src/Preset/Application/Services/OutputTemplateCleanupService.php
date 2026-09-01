<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;

class OutputTemplateCleanupService
{
    public function __construct(
        private PresetOutputTemplateRepositoryInterface $repo,
        private EntityManagerInterface $em,
        private CdnInterface $cdn,
    ) {
    }

    public function remove(PresetOutputTemplateEntity $template): void
    {
        $this->removeFileBinary($template->getFile());
        $this->repo->remove($template);
        $this->em->remove($template->getFile());
    }

    private function removeFileBinary(FileEntity $file): void
    {
        $path = '/' . ltrim($file->getObjectKey()->value, '/');

        try {
            if ($this->cdn->fileExists($path)) {
                $this->cdn->delete($path);
            }
        } catch (Throwable) {
            // Best effort cleanup only.
        }
    }
}
