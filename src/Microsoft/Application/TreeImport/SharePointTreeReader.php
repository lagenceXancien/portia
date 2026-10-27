<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;

/**
 * Reads the folders of a library from SharePoint, level by level, down to
 * the depth the screen shows. Files are left out. The reading stops after
 * a number of folders so that a huge library cannot hold the request:
 * the tree then says it is truncated.
 */
final class SharePointTreeReader
{
    public const MAX_DEPTH = 5;
    public const MAX_FOLDERS = 500;
    private const PAGE = 200;

    private int $read = 0;

    private bool $truncated = false;

    public function __construct(private SharePointBrowserInterface $browser)
    {
    }

    public function read(SharePointTarget $target, int $depth): SharePointFolderTree
    {
        $depth = max(1, min(self::MAX_DEPTH, $depth));
        $this->read = 0;
        $this->truncated = false;
        $rootId = $target->drive->getRootItemId() ?? $this->browser->root($target->context, $target->drive)->id;

        return new SharePointFolderTree($this->children($target, $rootId, '', 1, $depth), $depth, $this->truncated);
    }

    /** @return list<SharePointFolder> */
    private function children(
        SharePointTarget $target,
        string $parentId,
        string $parentPath,
        int $level,
        int $depth,
    ): array {
        $folders = [];
        foreach ($this->foldersOf($target, $parentId) as $item) {
            if ($this->read >= self::MAX_FOLDERS) {
                $this->truncated = true;
                break;
            }
            $this->read++;
            $path = $parentPath . '/' . $item->displayName;
            $children = $level < $depth ? $this->children($target, $item->id, $path, $level + 1, $depth) : [];
            $folders[] = new SharePointFolder($item->id, $item->displayName, $path, $children);
        }

        return $folders;
    }

    /** @return list<SharePointItem> */
    private function foldersOf(SharePointTarget $target, string $parentId): array
    {
        $items = [];
        $continuation = null;
        do {
            $page = $this->browser->children($target->context, $target->drive, $parentId, $continuation, self::PAGE);
            foreach ($page->items as $item) {
                if ($item->folder) {
                    $items[] = $item;
                }
            }
            $continuation = $page->continuation;
        } while ($continuation !== null);

        return $items;
    }
}
