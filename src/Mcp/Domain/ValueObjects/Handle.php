<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * A short public identifier for a connection, used to namespace the names of
 * its tools as the model sees them: mcp_{handle}_{tool}.
 *
 * Generated independently of the row's id, so the id never appears in text a
 * model reads. Ten hex characters -- 40 bits -- makes a collision a
 * one-in-a-million event even at a million connections, which is why there
 * is no retry-on-collision path: the unique index is the backstop, not a
 * routine part of creating a connection. It is also short enough to leave 49
 * characters of a provider's 64-character limit on function names for the
 * tool's own name.
 */
#[ORM\Embeddable]
class Handle implements JsonSerializable
{
    public const LENGTH = 10;

    #[ORM\Column(type: Types::STRING, name: 'handle', length: self::LENGTH, unique: true)]
    public readonly string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        if ($value === null) {
            $value = bin2hex(random_bytes(intdiv(self::LENGTH, 2)));
        }

        if (!preg_match('/^[0-9a-f]{' . self::LENGTH . '}$/', $value)) {
            throw new InvalidValueException(sprintf(
                'A connection handle is %d lowercase hex characters.',
                self::LENGTH
            ));
        }

        $this->value = $value;
    }

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
