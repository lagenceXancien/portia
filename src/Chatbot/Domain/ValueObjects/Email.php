<?php

declare(strict_types=1);

namespace Chatbot\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Shared\Domain\Exceptions\InvalidValueException;

#[ORM\Embeddable]
class Email implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: "email", nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        $val = $this->sanitizeValue($value);
        $this->ensureValueIsValid($val);
        $this->value = $val;
    }

    /** @inheritDoc */
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }

    private function sanitizeValue(?string $value): ?string
    {
        if (is_null($value)) {
            return null;
        }

        $val = trim($value);

        if (empty($val)) {
            return null;
        }

        // Remove + signs from email
        $val = str_replace('+', '', $val);

        return $val;
    }

    /**
     * @throws InvalidValueException
     */
    private function ensureValueIsValid(?string $value)
    {
        if (!is_null($value) && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidValueException(sprintf(
                '<%s> does not allow the value <%s>.',
                static::class,
                $value
            ));
        }
    }
}
