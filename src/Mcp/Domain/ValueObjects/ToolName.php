<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * A tool's name as its server knows it -- what tools/call is sent. Kept
 * exactly as given: altering it would call a different tool, or none.
 */
#[ORM\Embeddable]
class ToolName implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'remote_name', length: self::MAX_LENGTH)]
    public readonly string $value;

    public const MAX_LENGTH = 255;

    /**
     * @throws InvalidValueException
     */
    public function __construct(string $value)
    {
        if ($value === '' || strlen($value) > self::MAX_LENGTH) {
            throw new InvalidValueException(
                'A tool name must be 1 to 255 characters.'
            );
        }

        $this->value = $value;
    }


    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
