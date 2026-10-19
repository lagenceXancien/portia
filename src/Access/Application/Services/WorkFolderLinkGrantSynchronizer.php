<?php

declare(strict_types=1);

namespace Access\Application\Services;

use Access\Domain\ValueObjects\LinkShareMode;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;

final class WorkFolderLinkGrantSynchronizer
{
    public function __construct(
        private WorkFolderLinkRepositoryInterface $links,
        private WorkFolderLinkAccessService $linkAccess,
    ) {
    }

    public function syncFolderTree(WorkFolderEntity $folder, UserEntity $actor): int
    {
        $count = 0;
        foreach ($this->links->filterByFolder($folder) as $link) {
            if ($link->getShareMode() === LinkShareMode::LOCKED) {
                continue;
            }
            $this->linkAccess->reconcile($link, $actor);
            $count++;
        }
        foreach ($folder->getChildren() as $child) {
            $count += $this->syncFolderTree($child, $actor);
        }

        return $count;
    }
}
