<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

/**
 * Who may call a tool: the model, the server's own interface (an MCP App), or
 * both -- from the tool's "_meta.ui.visibility".
 *
 * A tool only its interface may call is never offered to the model; its
 * interface may call it from a chat, and only an interface from the same
 * connection. Stored as null when the server said nothing, which the
 * protocol defines as both.
 */
#[ORM\Embeddable]
class ToolVisibility implements JsonSerializable
{
    public const MODEL = 'model';
    public const APP = 'app';

    /** @var list<string>|null */
    #[ORM\Column(type: Types::JSON, name: 'visibility', nullable: true)]
    public readonly ?array $value;

    /**
     * @param array<mixed,mixed>|null $value Null for the protocol's default.
     *  Anything other than the two known audiences is dropped.
     */
    public function __construct(?array $value = null)
    {
        if ($value === null) {
            $this->value = null;
            return;
        }

        $this->value = array_values(array_intersect(
            [self::MODEL, self::APP],
            array_filter($value, 'is_string')
        ));
    }

    public function isModelVisible(): bool
    {
        return $this->value === null || in_array(self::MODEL, $this->value, true);
    }

    public function isAppVisible(): bool
    {
        return $this->value === null || in_array(self::APP, $this->value, true);
    }

    /** @return list<string> */
    #[Override]
    public function jsonSerialize(): array
    {
        return $this->value ?? [self::MODEL, self::APP];
    }
}
