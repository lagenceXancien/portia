<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class ErrorPart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $message,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'error';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return ['message' => $this->message];
    }
}
