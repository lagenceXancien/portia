<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use Override;

final class ErrorPart implements MessagePartInterface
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
    public static function fromArray(array $data): static
    {
        if (($data['type'] ?? '') !== 'error') {
            throw new InvalidArgumentException('Invalid error part data');
        }

        return new self((string) ($data['message'] ?? ''));
    }

    #[Override]
    public function toArray(): array
    {
        return [
            'type' => 'error',
            'message' => $this->message,
        ];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
