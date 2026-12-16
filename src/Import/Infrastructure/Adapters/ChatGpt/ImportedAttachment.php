<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

/**
 * A piece attached to an exported message: a file present in the export
 * (local path set), a web link, or a file the export could not fetch.
 */
final class ImportedAttachment
{
    public const LOCAL = 'local';
    public const LINK = 'link';
    public const MISSING = 'missing';

    public const FILE = 'file';
    public const IMAGE = 'image';

    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly ?string $url = null,
        public readonly ?string $localPath = null,
        public readonly string $type = self::FILE,
    ) {
    }

    public function isImage(): bool
    {
        return $this->type === self::IMAGE;
    }
}
