<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** One folder of the tree to build: a SharePoint folder, and what it is in the workspace. */
final class TreeNode
{
    /** @param list<TreeNode> $children */
    public function __construct(
        public readonly string $name,
        public readonly WorkFolderType $type,
        public readonly string $sharePointPath,
        public readonly string $itemId,
        public readonly array $children = [],
    ) {
    }

    /** The node and every node below it. */
    public function count(): int
    {
        $count = 1;
        foreach ($this->children as $child) {
            $count += $child->count();
        }

        return $count;
    }
}
