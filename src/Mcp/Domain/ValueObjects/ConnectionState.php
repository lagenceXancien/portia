<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * Where a connection is in its lifecycle -- whether it can be used right now.
 *
 * Decided by the system, from how the server last responded. Separate from
 * the connection's {@see Status}, which is the user's own on/off switch: a
 * connection can be ready and switched off, or switched on and waiting for
 * the user to sign in again.
 */
enum ConnectionState: string implements JsonSerializable
{
    /** Created, never successfully connected. */
    case PENDING = 'pending';

    /** Connected; its tools are offered to the model. */
    case READY = 'ready';

    /**
     * The user has to sign in again: a token was refused or could not be
     * refreshed, or stored credentials can no longer be decrypted.
     */
    case NEEDS_AUTH = 'needs_auth';

    /** The server failed in a way that signing in again would not fix. */
    case ERROR = 'error';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
