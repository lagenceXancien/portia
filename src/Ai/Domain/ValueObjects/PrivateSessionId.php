<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use JsonSerializable;
use Override;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * The private-mode session an item was created in.
 *
 * Minted by the browser the first time something is written while private mode
 * is on, and sent with every request after that. Items carrying it are
 * temporary, listed only to requests from the same session, and unreachable
 * from anywhere else. Null on every item created outside private mode.
 */
#[ORM\Embeddable]
class PrivateSessionId implements JsonSerializable
{
    #[ORM\Column(type: "uuid_binary", name: "private_session", nullable: true)]
    public readonly ?UuidInterface $value;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(null|string|UuidInterface $value = null)
    {
        if (is_string($value)) {
            if (!Uuid::isValid($value)) {
                throw new InvalidArgumentException(sprintf(
                    '<%s> does not accept the value <%s>.',
                    static::class,
                    $value
                ));
            }

            $value = Uuid::fromString($value);
        }

        $this->value = $value;
    }

    public static function generate(): self
    {
        return new self(Uuid::uuid4());
    }

    public function equals(PrivateSessionId $other): bool
    {
        return $this->value !== null
            && $other->value !== null
            && $this->value->equals($other->value);
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value?->toString();
    }
}
