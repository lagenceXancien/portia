<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * How the application identifies itself to a server's authorization server.
 */
enum OAuthClientMode: string implements JsonSerializable
{
    /** Register a client automatically (RFC 7591 dynamic registration). */
    case DYNAMIC = 'dynamic';

    /** A client ID, and optionally a secret, registered by hand. */
    case MANUAL = 'manual';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
