<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** One folder of a validated tree: a client at the first level, a project below. */
final class TreeNode
{
    /** @param list<TreeNode> $children */
    public function __construct(
        public readonly string $name,
        public readonly WorkFolderType $type,
        public readonly string $sharePointPath,
        public readonly array $children = [],
    ) {
    }

    /** The node and every node below it, parents first. */
    public function count(): int
    {
        $count = 1;
        foreach ($this->children as $child) {
            $count += $child->count();
        }

        return $count;
    }
}
