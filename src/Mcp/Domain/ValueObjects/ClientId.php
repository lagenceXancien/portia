<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * An OAuth client ID -- registered by hand on a connector, or issued by an
 * authorization server through dynamic registration.
 *
 * Embedded as "client_id" on the registration and with the prefix "oauth_"
 * on a connector.
 */
#[ORM\Embeddable]
class ClientId implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'client_id', length: 255, nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        $value = $value === null ? null : trim($value);

        if ($value !== null && strlen($value) > 255) {
            throw new InvalidValueException(
                'An OAuth client ID must be at most 255 characters.'
            );
        }

        $this->value = $value === '' ? null : $value;
    }


    public function isEmpty(): bool
    {
        return $this->value === null;
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
