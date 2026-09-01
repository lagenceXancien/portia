<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use Override;

final class ToolPart implements MessagePartInterface
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $params,
        public readonly string $state,
        public readonly ?string $result = null,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'tool';
    }

    #[Override]
    public static function fromArray(array $data): static
    {
        $type = $data['type'] ?? '';
        if ($type !== 'tool' && $type !== 'tool_call') {
            throw new InvalidArgumentException('Invalid tool part data');
        }

        $state = $data['state'] ?? null;
        if ($state === null) {
            $state = isset($data['result']) && $data['result'] !== null ? 'result' : 'call';
        }

        return new self(
            (string) ($data['id'] ?? uniqid('tool_', true)),
            (string) ($data['name'] ?? ''),
            is_array($data['params'] ?? null) ? $data['params'] : [],
            $state,
            isset($data['result']) ? (string) $data['result'] : null,
        );
    }

    #[Override]
    public function toArray(): array
    {
        return [
            'type' => 'tool',
            'id' => $this->id,
            'name' => $this->name,
            'params' => $this->params,
            'state' => $this->state,
            'result' => $this->result,
        ];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
