<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** A validated folder tree to build in a workspace, with the SharePoint site and library it maps. */
final class TreeDefinition
{
    /** @param list<TreeNode> $folders The clients, each with its projects below */
    public function __construct(
        public readonly string $site,
        public readonly string $drive,
        public readonly array $folders,
    ) {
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
