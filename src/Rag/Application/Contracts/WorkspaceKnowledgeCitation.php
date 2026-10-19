<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

use JsonSerializable;
use Override;

final readonly class WorkspaceKnowledgeCitation implements JsonSerializable
{
    /** @param list<int> $pages */
    public function __construct(
        public string $id,
        public string $sourceId,
        public string $title,
        public string $url,
        public array $pages = [],
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'source_id' => $this->sourceId,
            'title' => $this->title,
            'url' => $this->url,
            'pages' => $this->pages,
        ];
    }
}
