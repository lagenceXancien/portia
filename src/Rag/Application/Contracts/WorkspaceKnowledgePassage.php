<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

use JsonSerializable;
use Override;

final readonly class WorkspaceKnowledgePassage implements JsonSerializable
{
    /** @param list<int> $pages */
    public function __construct(
        public string $content,
        public float $score,
        public string $citationId,
        public array $pages = [],
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'content' => $this->content,
            'score' => $this->score,
            'citation_id' => $this->citationId,
            'pages' => $this->pages,
            'untrusted_external_content' => true,
        ];
    }
}
