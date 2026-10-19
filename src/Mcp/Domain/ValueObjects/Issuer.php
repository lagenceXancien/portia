<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * An OAuth authorization server's issuer identifier, with the hash it is
 * indexed by.
 *
 * The unique index is on the hash rather than the issuer: an index on up to
 * 512 characters of utf8mb4 exceeds MySQL's key length limit on older row
 * formats, which self-hosted installations may still use. Computing the hash
 * here, in the only place an issuer is made, keeps the two from ever
 * disagreeing.
 */
#[ORM\Embeddable]
class Issuer implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'issuer', length: 512)]
    public readonly string $value;

    #[ORM\Column(type: Types::STRING, name: 'issuer_hash', length: 64, unique: true, options: ['fixed' => true])]
    public readonly string $hash;

    /**
     * @throws InvalidValueException
     */
    public function __construct(string $value)
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > 512 || parse_url($value, PHP_URL_HOST) === null) {
            throw new InvalidValueException(
                'The authorization server has no usable issuer identifier.'
            );
        }

        $this->value = $value;
        $this->hash = self::hashOf($value);
    }

    /** The key a registration is looked up under. */
    public static function hashOf(string $issuer): string
    {
        return hash('sha256', trim($issuer));
    }

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
