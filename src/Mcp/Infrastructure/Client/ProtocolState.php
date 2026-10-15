<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Mcp\Domain\ValueObjects\ProtocolEra;

/**
 * What is known about talking to a server: its era, the version agreed on,
 * and -- for a legacy server that assigns one -- the session.
 *
 * Handed in from the connector and connection rows when a session starts,
 * and handed back when it ends so any change can be saved: detection is
 * costly enough to cache, and the protocol asks clients to.
 */
final class ProtocolState
{
    public function __construct(
        public readonly ProtocolEra $era = ProtocolEra::UNKNOWN,
        public readonly ?string $version = null,
        public readonly ?string $sessionId = null,
    ) {
    }

    public function withEra(ProtocolEra $era, ?string $version): self
    {
        // A different era or version means any old session is meaningless.
        return new self($era, $version, null);
    }

    public function withSession(?string $sessionId): self
    {
        return new self($this->era, $this->version, $sessionId);
    }

    public function forgotten(): self
    {
        return new self();
    }
}
