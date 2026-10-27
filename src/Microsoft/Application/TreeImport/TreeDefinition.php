<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** The folders to build in a workspace, as the owner chose them on the screen. */
final class TreeDefinition
{
    /** @param list<TreeNode> $folders The top level, each with its children below */
    public function __construct(public readonly array $folders)
    {
    }

    public function count(): int
    {
        $count = 0;
        foreach ($this->folders as $folder) {
            $count += $folder->count();
        }

        return $count;
    }
}
