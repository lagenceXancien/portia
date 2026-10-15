<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The OAuth "state" value that ties an authorization callback to the
 * sign-in that started it. 256 random bits, so it cannot be guessed.
 */
#[ORM\Embeddable]
class StateToken implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'state', length: 64, unique: true, options: ['fixed' => true])]
    public readonly string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        $value ??= bin2hex(random_bytes(32));

        if (!preg_match('/^[0-9a-f]{64}$/', $value)) {
            throw new InvalidValueException('Invalid sign-in state.');
        }

        $this->value = $value;
    }

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
