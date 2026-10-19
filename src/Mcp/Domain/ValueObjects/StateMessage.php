<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Why a connection is not ready, in words for the user.
 *
 * Never handed to a model: it can describe how the server behaved on the
 * network.
 */
#[ORM\Embeddable]
class StateMessage implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'state_message', length: 512, nullable: true)]
    public readonly ?string $value;

    public function __construct(?string $value = null)
    {
        $value = $value === null ? null : trim($value);
        $this->value = $value === null || $value === ''
            ? null
            : mb_substr($value, 0, 512);
    }


    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
