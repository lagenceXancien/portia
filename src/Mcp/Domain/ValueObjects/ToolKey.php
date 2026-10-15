<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * The name the model calls a tool by: mcp_{handle}_{slug}.
 *
 * Stored, never recomputed, so it stays the same when the server changes a
 * description, and stays resolvable from a tool call saved in an old
 * conversation. Bounded by what every model provider accepts as a function
 * name: at most 64 characters of letters, digits, underscore and dash.
 */
#[ORM\Embeddable]
class ToolKey implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: 'tool_key', length: self::MAX_LENGTH, unique: true)]
    public readonly string $value;

    public const MAX_LENGTH = 64;

    /** The namespace every connector tool name starts with. */
    public const PREFIX = 'mcp_';

    /**
     * @throws InvalidValueException
     */
    public function __construct(string $value)
    {
        if (
            strlen($value) > self::MAX_LENGTH
            || !preg_match('/^mcp_[a-z0-9_-]+$/', $value)
        ) {
            throw new InvalidValueException(sprintf(
                'Invalid tool key "%s".',
                mb_substr(preg_replace('/[^\x21-\x7e]/', '?', $value) ?? '', 0, 80)
            ));
        }

        $this->value = $value;
    }


    /**
     * Whether a tool name could belong to a connector at all -- a cheap check
     * that spares a database lookup for the application's own tools.
     */
    public static function looksLikeOne(string $name): bool
    {
        return str_starts_with($name, self::PREFIX);
    }

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
