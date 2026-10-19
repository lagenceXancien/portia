<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use JsonSerializable;
use Override;

/**
 * Plain text in a message.
 *
 * Deliberately not final: every provider's history builder decides what reaches
 * the model with an `instanceof TextPart` check, so subclassing is the only way
 * to add a part that carries text without touching all six of them. PresetPart
 * is the one subclass today.
 */
class TextPart implements MessagePartInterface
{
    public function __construct(
        public readonly string $text,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'text';
    }

    #[Override]
    public static function fromArray(array $data): static
    {
        if (($data['type'] ?? '') !== 'text') {
            throw new InvalidArgumentException('Invalid text part data');
        }

        return new self((string) ($data['text'] ?? $data['content'] ?? ''));
    }

    #[Override]
    public function toArray(): array
    {
        return [
            'type' => 'text',
            'text' => $this->text,
        ];
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
