<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Services\MediaFilename;
use File\Domain\Entities\AbstractFileEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * The download name of a creation for one viewer: MediaFilename's rule, with
 * the work folder named only to who may open that folder.
 */
final class MediaDownloadName
{
    public static function of(
        AbstractLibraryItemEntity $item,
        AbstractFileEntity $file,
        ?int $rank,
        ?UserEntity $viewer,
        ?WorkFolderAccessControl $folders = null,
    ): string {
        return MediaFilename::forItem($item, $file, $rank, $viewer, self::folderVisible($item, $viewer, $folders));
    }

    private static function folderVisible(
        AbstractLibraryItemEntity $item,
        ?UserEntity $viewer,
        ?WorkFolderAccessControl $folders,
    ): bool {
        $folder = $item->getWorkFolder();
        if ($viewer === null || $folder === null) {
            return false;
        }

        try {
            $folders ??= \Application::make(WorkFolderAccessControl::class);

            return $folders instanceof WorkFolderAccessControl
                && $folders->isGranted(Permission::WORK_FOLDER_READ, $viewer, $folder);
        } catch (Throwable) {
            // Unsure means unnamed: the workspace name stands in.
            return false;
        }
    }
}
