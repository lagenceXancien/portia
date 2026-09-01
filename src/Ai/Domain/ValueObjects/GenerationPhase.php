<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use JsonSerializable;
use Override;

class GenerationPhase implements JsonSerializable
{
    public function __construct(
        public readonly string $phase,
        public readonly ?string $label = null,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'phase' => $this->phase,
            'label' => $this->label,
        ];
    }
}
