<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\ObjectStorage;

use DateTimeImmutable;
use RuntimeException;

/**
 * Journal of a storage migration (US-074): one JSON object per line, one
 * line per file. It holds object keys, sizes and checksums, never the
 * content of a file.
 */
final class MigrationJournal
{
    /** @var array<string, int> */
    private array $counts = [];

    public function __construct(
        private string $path,
    ) {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('The journal directory cannot be created.');
        }

        // Object keys tell who owns what: the journal is for the operator only.
        if (!touch($this->path) || !chmod($this->path, 0600)) {
            throw new RuntimeException('The journal file cannot be created.');
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @param array<string, scalar|null> $entry */
    public function record(string $status, array $entry): void
    {
        $this->counts[$status] = ($this->counts[$status] ?? 0) + 1;
        $line = ['time' => (new DateTimeImmutable())->format(DATE_ATOM), 'status' => $status] + $entry;

        file_put_contents(
            $this->path,
            json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL,
            FILE_APPEND | LOCK_EX,
        );
    }

    /** @return array<string, int> Number of files per status. */
    public function counts(): array
    {
        ksort($this->counts);

        return $this->counts;
    }

    public function count(string $status): int
    {
        return $this->counts[$status] ?? 0;
    }
}
