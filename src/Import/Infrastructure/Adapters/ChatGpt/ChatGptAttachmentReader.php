<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

/**
 * Sorts the attachments of an exported message: files present in the export
 * next to the JSON file, web links, and files the export could not fetch.
 * The same link or file given twice in a message is kept once.
 */
final class ChatGptAttachmentReader
{
    private const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif'];

    /**
     * @param mixed $raw The "attachments" value of a message
     * @return list<ImportedAttachment>
     */
    public function read(mixed $raw, string $directory): array
    {
        $attachments = [];
        $seen = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $attachment = $this->attachment($item, $directory);
            $key = strtolower($attachment->url ?? $attachment->localPath ?? $attachment->name);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $attachments[] = $attachment;
        }

        return $attachments;
    }

    /**
     * The text of a message completed with its links and missing files, so
     * that nothing the user had under the eyes disappears.
     *
     * @param list<ImportedAttachment> $attachments
     */
    public function describe(string $text, array $attachments): string
    {
        $lines = [];
        foreach ($attachments as $attachment) {
            if ($attachment->kind === ImportedAttachment::LINK && !str_contains($text, (string) $attachment->url)) {
                $named = $attachment->name !== '' && $attachment->name !== $attachment->url;
                $lines[] = '- ' . ($named ? $attachment->name . ': ' : '') . $attachment->url;
            }
            if ($attachment->kind === ImportedAttachment::MISSING) {
                $lines[] = '- ' . $attachment->name . ' (file missing from the export)';
            }
        }
        if ($lines === []) {
            return $text;
        }

        return trim($text . "\n\n" . implode("\n", $lines));
    }

    /** @param array<string, mixed> $item */
    private function attachment(array $item, string $directory): ImportedAttachment
    {
        $name = trim((string) ($item['name'] ?? ''));
        $url = trim((string) ($item['url'] ?? ''));
        $localPath = trim((string) ($item['localPath'] ?? ''));
        if ($localPath !== '' && !str_contains($localPath, '..') && is_file($directory . '/' . $localPath)) {
            return new ImportedAttachment(
                ImportedAttachment::LOCAL,
                $name !== '' ? $name : basename($localPath),
                null,
                $localPath,
                $this->type($item, $localPath),
            );
        }
        if (preg_match('#^https?://#i', $url) === 1) {
            return new ImportedAttachment(ImportedAttachment::LINK, $name, $url);
        }

        $fallback = (string) ($item['id'] ?? 'file');

        return new ImportedAttachment(ImportedAttachment::MISSING, $name !== '' ? $name : $fallback);
    }

    /** @param array<string, mixed> $item */
    private function type(array $item, string $localPath): string
    {
        $extension = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
        if (($item['kind'] ?? '') === ImportedAttachment::IMAGE || in_array($extension, self::IMAGE_EXTENSIONS, true)) {
            return ImportedAttachment::IMAGE;
        }

        return ImportedAttachment::FILE;
    }
}
