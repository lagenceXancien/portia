<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Where a connector's icon is served from: an absolute http(s) URL, or a
 * path on this site such as a plugin's published asset.
 */
#[ORM\Embeddable]
class IconUrl implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'icon_url', length: 512, nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        $value = $value === null ? null : trim($value);

        if ($value === null || $value === '') {
            $this->value = null;
            return;
        }

        if (strlen($value) > 512) {
            throw new InvalidValueException(
                'An icon URL must be at most 512 characters.'
            );
        }

        if (
            !preg_match('#^https?://#i', $value)
            && !(str_starts_with($value, '/') && !str_starts_with($value, '//'))
        ) {
            throw new InvalidValueException(
                'An icon must be an http(s) URL or a path on this site.'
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
