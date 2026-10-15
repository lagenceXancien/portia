<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * How many of a connector's tools may be offered to the model per request.
 * Empty uses the global default.
 */
#[ORM\Embeddable]
class MaxTools implements JsonSerializable
{
    #[ORM\Column(type: Types::SMALLINT, name: 'max_tools', nullable: true)]
    public readonly ?int $value;

    public const LIMIT = 128;

    public function __construct(?int $value = null)
    {
        $this->value = $value === null ? null : max(1, min($value, self::LIMIT));
    }


    #[Override]
    public function jsonSerialize(): ?int
    {
        return $this->value;
    }
}
