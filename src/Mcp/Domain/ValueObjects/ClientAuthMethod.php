<?php

declare(strict_types=1);

namespace Mcp\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * How a client proves its identity at an authorization server's token
 * endpoint (RFC 7591 "token_endpoint_auth_method").
 */
enum ClientAuthMethod: string implements JsonSerializable
{
    /** A public client: no secret, PKCE alone protects the exchange. */
    case NONE = 'none';

    /** The ID and secret in an HTTP Basic Authorization header. */
    case CLIENT_SECRET_BASIC = 'client_secret_basic';

    /** The ID and secret as form fields in the request body. */
    case CLIENT_SECRET_POST = 'client_secret_post';

    /**
     * The method to use with a secret, given what the server advertises.
     * Basic is the default the OAuth metadata specification assumes when a
     * server says nothing.
     *
     * @param list<string> $supported
     */
    public static function forSecret(array $supported): self
    {
        if ($supported === [] || in_array(self::CLIENT_SECRET_BASIC->value, $supported, true)) {
            return self::CLIENT_SECRET_BASIC;
        }

        return in_array(self::CLIENT_SECRET_POST->value, $supported, true)
            ? self::CLIENT_SECRET_POST
            : self::CLIENT_SECRET_BASIC;
    }

    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
