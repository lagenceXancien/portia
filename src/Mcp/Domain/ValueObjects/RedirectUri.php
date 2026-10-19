<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The callback a client registration was made for. The authorization server
 * only returns users to this exact address.
 */
#[ORM\Embeddable]
class RedirectUri implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'redirect_uri', length: 512)]
    public readonly string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(string $value)
    {
        $value = trim($value);

        if (
            $value === ''
            || strlen($value) > 512
            || parse_url($value, PHP_URL_HOST) === null
            || !preg_match('#^https?://#i', $value)
        ) {
            throw new InvalidValueException('The redirect URI is not a usable URL.');
        }

        $this->value = $value;
    }


    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
