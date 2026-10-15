<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

final readonly class MicrosoftClientId
{
    public string $value;

    public function __construct(string $value)
    {
        $value = strtolower(trim($value));
        if (!Uuid::isValid($value)) {
            throw new InvalidArgumentException('Invalid Microsoft application identifier.');
        }

        $this->value = $value;
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->value, $other->value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
