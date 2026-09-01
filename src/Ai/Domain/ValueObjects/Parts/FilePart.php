<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use Override;

final class FilePart implements MessagePartInterface
{
    public function __construct(
        public readonly string $id,
        public readonly string $object,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'file';
    }

    #[Override]
    public static function fromArray(array $data): static
    {
        if (($data['type'] ?? '') !== 'file' && ($data['type'] ?? '') !== 'library_item') {
            throw new InvalidArgumentException('Invalid file part data');
        }

        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['object'] ?? 'image'),
        );
    }

    #[Override]
    public function toArray(): array
    {
        return [
            'type' => 'file',
            'id' => $this->id,
            'object' => $this->object,
        ];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
