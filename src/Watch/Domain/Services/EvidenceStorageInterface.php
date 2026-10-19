<?php

declare(strict_types=1);

namespace Watch\Domain\Services;

interface EvidenceStorageInterface
{
    /** @param array<string,string> $metadata */
    public function put(string $key, string $contents, array $metadata = []): void;
    public function read(string $key): string;
    public function delete(string $key): void;
    public function deletePrefix(string $prefix): void;
    public function exists(string $key): bool;
}
