<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** Turns the folders SharePoint shows and the owner's choice into the tree to build. */
final class TreeChoiceApplier
{
    public function apply(SharePointFolderTree $tree, TreeChoice $choice): TreeDefinition
    {
        return new TreeDefinition($this->nodes($tree->folders, $choice, 1));
    }

    /**
     * @param list<SharePointFolder> $folders
     * @return list<TreeNode>
     */
    private function nodes(array $folders, TreeChoice $choice, int $level): array
    {
        $nodes = [];
        foreach ($folders as $folder) {
            if ($choice->isIgnored($folder)) {
                continue;
            }
            $nodes[] = new TreeNode(
                trim($folder->name),
                $choice->typeOf($folder, $level),
                $folder->path,
                $folder->itemId,
                $this->nodes($folder->children, $choice, $level + 1),
            );
        }

        return $nodes;
    }
}
