<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;

/**
 * Writes the skeleton of a tree file from the folders of a connected
 * library: names, paths, the type deduced from the depth. The owner then
 * removes what must not become a Portia folder and validates the names;
 * the import reads the result as it is.
 */
final class SharePointTreeExporter
{
    private const PAGE = 200;

    public function __construct(private SharePointBrowserInterface $browser)
    {
    }

    /**
     * @param string $root Path of the folder whose children are the clients; the library root by default
     * @param int $depth How many levels below the root are read
     * @return array<string, mixed> The tree file, ready to be encoded as JSON
     */
    public function export(SharePointTarget $target, string $root = '/', int $depth = 6): array
    {
        $rootPath = '/' . trim($root, '/');
        $rootId = $this->rootItemId($target, $rootPath);

        return [
            'site' => $target->site->getWebUrl(),
            'drive' => $target->drive->getDriveId(),
            'folders' => $this->children($target, $rootId, $rootPath === '/' ? '' : $rootPath, 1, max(1, $depth)),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function children(SharePointTarget $target, string $parentId, string $path, int $level, int $depth): array
    {
        $nodes = [];
        $continuation = null;
        do {
            $page = $this->browser->children($target->context, $target->drive, $parentId, $continuation, self::PAGE);
            foreach ($page->items as $item) {
                if (!$item instanceof SharePointItem || !$item->folder) {
                    continue;
                }
                $node = [
                    'name' => $item->displayName,
                    'type' => $level === 1 ? 'client' : 'project',
                    'sharepoint_path' => $path . '/' . $item->displayName,
                ];
                $below = $level < $depth
                    ? $this->children($target, $item->id, $node['sharepoint_path'], $level + 1, $depth)
                    : [];
                if ($below !== []) {
                    $node['children'] = $below;
                }
                $nodes[] = $node;
            }
            $continuation = $page->continuation;
        } while ($continuation !== null);
        usort($nodes, static fn (array $first, array $second): int => strcasecmp($first['name'], $second['name']));

        return $nodes;
    }

    private function rootItemId(SharePointTarget $target, string $rootPath): string
    {
        $resolver = new SharePointPathResolver($this->browser, $target->drive, $target->context);

        return $resolver->folderItemId($rootPath);
    }
}
