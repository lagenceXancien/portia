<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * One line saying what a connector does, shown on its card and under its
 * name. The description is the longer text on its own page.
 */
#[ORM\Embeddable]
class Tagline implements JsonSerializable
{
    public const MAX_LENGTH = 160;

    #[ORM\Column(type: Types::STRING, name: 'tagline', length: self::MAX_LENGTH, nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        $value = $value === null ? null : trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        if ($value === null || $value === '') {
            $this->value = null;
            return;
        }

        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw new InvalidValueException(sprintf(
                'A tagline must be at most %d characters.',
                self::MAX_LENGTH
            ));
        }

        $this->value = $value;
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
