<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class ReasoningDeltaPart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $delta,
        public readonly int $sectionIndex = 0,
        public readonly ?string $title = null,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'reasoning-delta';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'delta' => $this->delta,
            'sectionIndex' => $this->sectionIndex,
            'title' => $this->title,
        ];
    }
}
