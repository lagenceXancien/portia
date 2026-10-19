<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The stable key of a catalogue connector -- what plans refer to and what a
 * plugin updates its entries by.
 *
 * Empty for a workspace's own connectors. The column is unique, and since a
 * unique index treats nulls as distinct, those never collide.
 */
#[ORM\Embeddable]
class Slug implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'slug', length: 64, nullable: true, unique: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        if ($value !== null && !preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $value)) {
            throw new InvalidValueException(
                'A catalogue slug is lowercase letters, digits and dashes.'
            );
        }

        $this->value = $value;
    }


    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
