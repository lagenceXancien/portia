<?php

declare(strict_types=1);

namespace Composio\Domain\ValueObjects;

/**
 * PENDING covers the gap between asking Composio for an authorization link
 * and the person coming back from it: the row exists so a second click does
 * not open a second connection, but nothing can be executed with it yet.
 */
enum ComposioConnectionState: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case FAILED = 'failed';
    case REVOKED = 'revoked';
}
