<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * Which generation of the protocol a server speaks over Streamable HTTP.
 *
 * Legacy is 2025-03-26 through 2025-11-25: an initialize handshake and a
 * session id. Modern is 2026-07-28 onward: stateless, with no handshake and
 * the version on every request. Detected on first contact and cached, since
 * it belongs to the server and does not change from one request to the next.
 */
enum ProtocolEra: string implements JsonSerializable
{
    case UNKNOWN = 'unknown';
    case LEGACY = 'legacy';
    case MODERN = 'modern';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
