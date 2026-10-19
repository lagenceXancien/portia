<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * How a connector authenticates, matching the three choices offered when a
 * server is added.
 */
enum AuthMode: string implements JsonSerializable
{
    /** No sign-in: open access, or an API key sent as a request header. */
    case NONE = 'none';

    /** Each user signs in through the server's OAuth flow before any use. */
    case OAUTH = 'oauth';

    /**
     * Connect without credentials first, and prompt for sign-in only when
     * the server asks -- for servers that offer some tools anonymously.
     */
    case OAUTH_ON_DEMAND = 'oauth_on_demand';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
