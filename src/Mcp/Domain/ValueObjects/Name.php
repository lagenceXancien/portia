<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * A connector's display name.
 */
#[ORM\Embeddable]
class Name implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'name', length: self::MAX_LENGTH)]
    public readonly string $value;

    public const MAX_LENGTH = 128;

    /**
     * @throws InvalidValueException
     */
    public function __construct(string $value)
    {
        $value = trim($value);

        if ($value === '') {
            throw new InvalidValueException('The connector name is required.');
        }

        $this->value = mb_substr($value, 0, self::MAX_LENGTH);
    }


    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
