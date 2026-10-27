<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

/** One folder of a library as SharePoint shows it, with the folders below it. */
final class SharePointFolder
{
    /** @param list<SharePointFolder> $children */
    public function __construct(
        public readonly string $itemId,
        public readonly string $name,
        public readonly string $path,
        public readonly array $children = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->itemId,
            'name' => $this->name,
            'path' => $this->path,
            'children' => array_map(static fn (SharePointFolder $child): array => $child->toArray(), $this->children),
        ];
    }
}
