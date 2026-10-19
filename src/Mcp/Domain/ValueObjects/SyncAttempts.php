<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Consecutive failed attempts to refresh a connection's tools, for backing
 * off a server that is down.
 */
#[ORM\Embeddable]
class SyncAttempts implements JsonSerializable
{
    #[ORM\Column(type: Types::SMALLINT, name: 'sync_attempts')]
    public readonly int $value;

    public function __construct(int $value = 0)
    {
        $this->value = max(0, min($value, 32767));
    }


    public function increment(): self
    {
        return new self($this->value + 1);
    }

    #[Override]
    public function jsonSerialize(): int
    {
        return $this->value;
    }
}
