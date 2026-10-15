<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * Where the client identity used for one sign-in came from -- and so where
 * its secret, if any, is to be found again when a token is refreshed.
 */
enum OAuthClientSource: string implements JsonSerializable
{
    /** Entered on the connector by whoever added it. */
    case MANUAL = 'manual';

    /**
     * This site's own client metadata document, whose URL is the client ID.
     * Nothing is registered or stored; there is never a secret.
     */
    case METADATA_DOCUMENT = 'metadata_document';

    /** Registered automatically with the authorization server (RFC 7591). */
    case REGISTRATION = 'registration';

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
