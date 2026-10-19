<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Parts;

use InvalidArgumentException;
use Override;

final class ErrorPart implements MessagePartInterface
{
    public function __construct(
        public readonly string $message,
        public readonly ?string $code = null,
        public readonly ?string $reference = null,
        // The streamed failure carries it, the stored one used to drop it, so
        // reopening a conversation lost the only clue that trying again could
        // work and the answer offered no way forward.
        public readonly ?bool $retryable = null,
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

        // Both fields postdate the rows already in the database, so an old
        // failure rehydrates as an uncategorised one rather than refusing to
        // load the conversation it belongs to.
        return new self(
            (string) ($data['message'] ?? ''),
            self::optionalString($data['code'] ?? null),
            self::optionalString($data['reference'] ?? null),
            is_bool($data['retryable'] ?? null) ? $data['retryable'] : null,
        );
    }

    #[Override]
    public function toArray(): array
    {
        $data = [
            'type' => 'error',
            'message' => $this->message,
        ];

        if ($this->code !== null) {
            $data['code'] = $this->code;
        }

        if ($this->reference !== null) {
            $data['reference'] = $this->reference;
        }

        if ($this->retryable !== null) {
            $data['retryable'] = $this->retryable;
        }

        return $data;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function optionalString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
