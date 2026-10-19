<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

/**
 * The behaviour hints a server reports for a tool: readOnlyHint,
 * destructiveHint, idempotentHint, openWorldHint.
 *
 * Only the server vouches for these -- a server can call a destructive tool
 * read-only. They decide how tools are grouped for the user, never whether a
 * call is allowed.
 */
#[ORM\Embeddable]
class Annotations implements JsonSerializable
{
    /** @var array<string,mixed>|null */
    #[ORM\Column(type: Types::JSON, name: 'annotations', nullable: true)]
    public readonly ?array $value;

    /**
     * @param array<string,mixed>|null $value
     */
    public function __construct(?array $value = null)
    {
        $this->value = $value === [] ? null : $value;
    }

    public function isReadOnly(): bool
    {
        return $this->flag('readOnlyHint') === true;
    }

    /**
     * The protocol's default for a hint left out is "destructive", so only an
     * explicit false counts as not.
     */
    public function isDestructive(): bool
    {
        return $this->flag('destructiveHint') !== false;
    }

    public function isIdempotent(): bool
    {
        return $this->flag('idempotentHint') === true;
    }

    /**
     * Whether the server said anything about the tool's behaviour at all.
     * Without that, the defaults the protocol assumes are no information.
     */
    public function hasBehaviourHints(): bool
    {
        return $this->flag('readOnlyHint') !== null
            || $this->flag('destructiveHint') !== null
            || $this->flag('idempotentHint') !== null;
    }

    public function isEmpty(): bool
    {
        return $this->value === null;
    }

    /**
     * A hint's value, only if it really is a boolean. A server sending
     * "true" as a string does not get to count as having said yes.
     */
    private function flag(string $name): ?bool
    {
        $value = $this->value[$name] ?? null;

        return is_bool($value) ? $value : null;
    }

    /** @return array<string,mixed>|null */
    #[Override]
    public function jsonSerialize(): ?array
    {
        return $this->value;
    }
}
