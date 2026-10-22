<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use RuntimeException;

/**
 * Finds a folder of a library from its path, as the tree file names it.
 * Graph has no lookup by path for the application, so the resolver walks
 * the children of the root, one segment at a time, and remembers every
 * folder it met: the paths of a tree share their first segments.
 */
final class SharePointPathResolver
{
    private const PAGE = 200;

    /** @var array<string, string> Lowercase path to the item id of the folder */
    private array $known = [];

    public function __construct(
        private SharePointBrowserInterface $browser,
        private SharePointDriveSelectionEntity $drive,
        private GraphSecurityContext $context,
    ) {
    }

    /** @throws RuntimeException when a segment of the path is not a folder of the library */
    public function folderItemId(string $sharePointPath): string
    {
        $path = '/' . trim($sharePointPath, '/');
        $parentId = $this->rootId();
        $walked = '';
        foreach ($path === '/' ? [] : explode('/', trim($path, '/')) as $segment) {
            $walked .= '/' . $segment;
            $parentId = $this->known[mb_strtolower($walked)]
                ?? $this->child($parentId, $segment, $walked);
        }

        return $parentId;
    }

    private function rootId(): string
    {
        if (!isset($this->known['/'])) {
            $this->known['/'] = $this->drive->getRootItemId()
                ?? $this->browser->root($this->context, $this->drive)->id;
        }

        return $this->known['/'];
    }

    private function child(string $parentId, string $segment, string $walked): string
    {
        $continuation = null;
        do {
            $page = $this->browser->children($this->context, $this->drive, $parentId, $continuation, self::PAGE);
            foreach ($page->items as $item) {
                if ($item instanceof SharePointItem && $item->folder && $this->sameName($item->displayName, $segment)) {
                    $this->known[mb_strtolower($walked)] = $item->id;

                    return $item->id;
                }
            }
            $continuation = $page->continuation;
        } while ($continuation !== null);

        throw new RuntimeException(
            sprintf('SharePoint folder not found: %s (no folder "%s" there)', $walked, $segment),
        );
    }

    private function sameName(string $first, string $second): bool
    {
        return mb_strtolower(trim($first)) === mb_strtolower(trim($second));
    }
}
