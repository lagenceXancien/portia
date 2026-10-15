<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

use DomainException;
use Microsoft\Application\SharePoint\SharePointItem;

final class SharePointImportPolicy
{
    /** @var array<string, list<string>> */
    private const TYPES = [
        'pdf' => ['application/pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'txt' => ['text/plain'],
        'md' => ['text/markdown', 'text/plain'],
        'csv' => ['text/csv', 'text/plain'],
        'json' => ['application/json', 'text/json', 'text/plain'],
        'html' => ['text/html'],
        'htm' => ['text/html'],
    ];

    public function __construct(private int $maxBytes = 26214400)
    {
    }

    public function assertAllowed(SharePointItem $item): string
    {
        if ($item->folder || $item->size < 1 || $item->size > $this->maxBytes) {
            throw new DomainException('SharePoint file is outside the import policy.');
        }
        $extension = strtolower(pathinfo($item->displayName, PATHINFO_EXTENSION));
        if (!isset(self::TYPES[$extension])) {
            throw new DomainException('SharePoint file type is not supported.');
        }
        $mime = strtolower(trim($item->mimeType ?? self::TYPES[$extension][0]));
        if (!in_array($mime, self::TYPES[$extension], true)) {
            throw new DomainException('SharePoint file MIME type does not match its extension.');
        }

        return $mime;
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    public function assertObservedMime(string $name, string $declared, string $observed): void
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $allowed = self::TYPES[$extension] ?? [];
        if ($extension === 'docx') {
            $allowed[] = 'application/zip';
        }
        if (in_array($extension, ['txt', 'md', 'csv', 'json'], true)) {
            $allowed[] = 'text/plain';
        }
        if (!in_array(strtolower($declared), $allowed, true) || !in_array(strtolower($observed), $allowed, true)) {
            throw new SharePointImportContentException('IMPORT_MIME_MISMATCH');
        }
    }
}
