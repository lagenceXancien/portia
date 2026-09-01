<?php

declare(strict_types=1);

namespace Plugin\Domain\ValueObjects;

use JsonSerializable;
use Override;

class PluginHealth implements JsonSerializable
{
    public function __construct(
        public readonly string $name,
        public readonly string $error,
        public readonly string $file,
        public readonly int $line,
        public readonly string $appVersion,
        public readonly string $updatedAt,
    ) {}

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'error' => $this->error,
            'file' => $this->file,
            'line' => $this->line,
            'app_version' => $this->appVersion,
            'updated_at' => $this->updatedAt,
        ];
    }
}
