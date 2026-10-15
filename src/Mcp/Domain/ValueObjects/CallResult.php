<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * A tool's result exactly as its server sent it (a CallToolResult), kept for
 * the tool's interface. The model is given a rendered, fenced copy instead;
 * this one never reaches the model.
 *
 * Untrusted third-party data: only ever handed to the interface's sandbox.
 */
#[ORM\Embeddable]
class CallResult implements JsonSerializable
{
    /** Matches what the client accepts for a whole call response. */
    public const MAX_BYTES = 1048576;

    /** @var array<string,mixed> */
    #[ORM\Column(type: Types::JSON, name: 'result')]
    public readonly array $value;

    /**
     * @param array<string,mixed> $value
     * @throws InvalidValueException When it is too large to keep.
     */
    public function __construct(array $value = [])
    {
        if (strlen((string) json_encode($value)) > self::MAX_BYTES) {
            throw new InvalidValueException(
                'A tool result kept for its interface must be at most 1 MB.'
            );
        }

        $this->value = $value;
    }

    /** @return array<string,mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return $this->value;
    }
}
