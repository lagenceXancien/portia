<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Who makes the server behind a connector -- "by Notion" -- and where to
 * find them. Both parts are optional; a link without a name is not shown.
 */
#[ORM\Embeddable]
class Publisher implements JsonSerializable
{
    public const MAX_NAME_LENGTH = 128;

    #[ORM\Column(type: Types::STRING, name: 'publisher_name', length: self::MAX_NAME_LENGTH, nullable: true)]
    public readonly ?string $name;

    #[ORM\Column(type: Types::STRING, name: 'publisher_url', length: 512, nullable: true)]
    public readonly ?string $url;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $name = null, ?string $url = null)
    {
        $name = $name === null ? null : trim($name);
        $name = $name === '' ? null : $name;

        if ($name !== null && mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidValueException(sprintf(
                'A publisher name must be at most %d characters.',
                self::MAX_NAME_LENGTH
            ));
        }

        $this->name = $name;
        $this->url = ConnectorLinks::normalise($url, 'publisher');
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'url' => $this->url,
        ];
    }
}
