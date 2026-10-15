<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * A tool's position in its server's listing. The protocol makes that order
 * deterministic, so keeping it keeps the tools offered to the model in a
 * stable order -- which is what lets providers cache the prompt.
 */
#[ORM\Embeddable]
class SortOrder implements JsonSerializable
{
    #[ORM\Column(type: Types::SMALLINT, name: 'sort_order')]
    public readonly int $value;

    public function __construct(int $value = 0)
    {
        $this->value = max(0, min($value, 32767));
    }


    #[Override]
    public function jsonSerialize(): int
    {
        return $this->value;
    }
}
