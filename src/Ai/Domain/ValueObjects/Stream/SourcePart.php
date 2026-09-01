<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class SourcePart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $url,
        public readonly ?string $title = null,
        public readonly ?string $snippet = null,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'source';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'url' => $this->url,
            'title' => $this->title,
            'snippet' => $this->snippet,
        ];
    }
}
