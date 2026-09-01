<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use DateTimeInterface;

final class WorkFolderContextBlockData
{
    public function __construct(
        public readonly string $sourceType,
        public readonly ?string $sourceId,
        public readonly string $sourceKey,
        public readonly string $title,
        public readonly string $content,
        public readonly ?array $metadata = null,
        public readonly float $importance = 0.5,
        public readonly ?DateTimeInterface $sourceUpdatedAt = null,
    ) {
    }

    public function hash(): string
    {
        return hash('sha256', json_encode([
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'source_key' => $this->sourceKey,
            'title' => $this->title,
            'content' => $this->content,
            'metadata' => $this->metadata,
            'importance' => $this->importance,
            'source_updated_at' => $this->sourceUpdatedAt?->getTimestamp(),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: $this->content);
    }

    public function vectorText(string $blockId): string
    {
        return sprintf(
            "[[work_folder_context_block_id:%s]]\nType: %s\nTitle: %s\n%s",
            $blockId,
            $this->sourceType,
            $this->title,
            $this->content
        );
    }
}
