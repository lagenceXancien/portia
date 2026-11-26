<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

/** One exported conversation file in an import plan. */
final class ChatGptImportPlanRow
{
    public const KEPT = 'kept';
    public const DROPPED = 'dropped';
    public const IMAGES = 'images';
    public const LINKS = 'links';
    public const MISSING = 'missing';

    /**
     * @param array<string, int> $counts Messages kept and dropped, files, links and missing files
     * @param list<string> $localFiles Paths, relative to the file's directory, of the attachments present in the export
     */
    public function __construct(
        public readonly string $path,
        public readonly string $status,
        public readonly string $title = '',
        public readonly array $counts = [],
        public readonly array $localFiles = [],
        public readonly string $detail = '',
    ) {
    }

    public function count(string $what): int
    {
        return $this->counts[$what] ?? 0;
    }
}
