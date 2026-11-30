<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\VideoEntity;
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

    /**
     * Where a download button fetches this output file: the library route that
     * names it (Content-Disposition), same origin as the page, under the item's
     * read check. Built here, like a document's file URL, so the screens never
     * spell the route themselves.
     */
    public static function url(AbstractLibraryItemEntity $item, AbstractFileEntity $file): string
    {
        $type = $item instanceof VideoEntity ? 'videos' : 'images';

        return '/api/library/' . $type . '/' . $item->getId() . '/files/' . $file->getId() . '/content';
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
