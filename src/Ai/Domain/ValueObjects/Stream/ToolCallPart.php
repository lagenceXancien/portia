<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class ToolCallPart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $params = [],
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'tool-call';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'params' => $this->params,
        ];
    }
}
