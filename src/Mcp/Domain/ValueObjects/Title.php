<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * A tool's display title, as its server reported it.
 */
#[ORM\Embeddable]
class Title implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'title', length: 255, nullable: true)]
    public readonly ?string $value;

    public function __construct(?string $value = null)
    {
        $value = $value === null ? null : trim($value);
        $this->value = $value === null || $value === ''
            ? null
            : mb_substr($value, 0, 255);
    }


    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
