<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

final class ToolResultPart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $params,
        public readonly string $result,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'tool-result';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'params' => $this->params,
            'result' => $this->result,
        ];
    }
}
