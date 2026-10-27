<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** The folders of a library down to a depth, and whether the reading stopped short. */
final class SharePointFolderTree
{
    /** @param list<SharePointFolder> $folders */
    public function __construct(
        public readonly array $folders,
        public readonly int $depth,
        public readonly bool $truncated,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'depth' => $this->depth,
            'truncated' => $this->truncated,
            'folders' => array_map(static fn (SharePointFolder $folder): array => $folder->toArray(), $this->folders),
        ];
    }
}
