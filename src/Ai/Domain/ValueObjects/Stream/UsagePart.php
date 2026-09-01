<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Billing\Domain\ValueObjects\CreditCount;
use Override;

/**
 * Cumulative-so-far total cost. Each provider normalizes its own API semantics
 * before emitting; the handler overwrites its tracked total on each usage part.
 */
final class UsagePart extends AbstractStreamPart
{
    public function __construct(
        public readonly CreditCount $cost,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'usage';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return ['cost' => $this->cost->value];
    }
}
