<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class ReasoningSectionStartPart extends AbstractStreamPart
{
    public function __construct(
        public readonly int $index,
        public readonly ?string $title = null,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'reasoning-section-start';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'index' => $this->index,
            'title' => $this->title,
        ];
    }
}
