<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The session a legacy-era server assigned on initialisation, sent back on
 * every later request. Modern servers have no sessions.
 *
 * The protocol limits it to visible ASCII, which is also what makes it safe
 * to send back as a header.
 */
#[ORM\Embeddable]
class SessionId implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'session_id', length: 512, nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        if ($value === '') {
            $value = null;
        }

        if ($value !== null && !preg_match('/^[\x21-\x7e]{1,512}$/', $value)) {
            throw new InvalidValueException(
                'The server assigned a session ID that cannot be sent back.'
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
