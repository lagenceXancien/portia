<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Free-form description -- of a connector for people browsing the catalogue,
 * or of a tool as its server reported it. A tool's description is untrusted
 * text from a third party and is sanitised before any model sees it.
 */
#[ORM\Embeddable]
class Description implements JsonSerializable
{
    #[ORM\Column(type: Types::TEXT, name: 'description', nullable: true)]
    public readonly ?string $value;

    public function __construct(?string $value = null)
    {
        $value = $value === null ? null : trim($value);
        $this->value = $value === null || $value === ''
            ? null
            : $value;
    }


    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
