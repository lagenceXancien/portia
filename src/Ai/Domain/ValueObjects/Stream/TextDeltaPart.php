<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class TextDeltaPart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $delta,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'text-delta';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return ['delta' => $this->delta];
    }
}
