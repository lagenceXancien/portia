<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The protocol revision a server agreed to speak, e.g. "2025-06-18".
 */
#[ORM\Embeddable]
class ProtocolVersion implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'protocol_version', length: 32, nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        if ($value !== null && !preg_match('/^[0-9A-Za-z._-]{1,32}$/', $value)) {
            throw new InvalidValueException(
                'The server reported an unrecognisable protocol version.'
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
