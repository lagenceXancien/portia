<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth\Exceptions;

/**
 * The authorization server offers no way to obtain a client ID
 * automatically, so one has to be registered with it by hand and entered
 * on the connector.
 */
class ClientIdRequiredException extends OAuthException
{
    public function __construct()
    {
        parent::__construct(
            'This server does not support automatic client registration. '
                . 'Register an OAuth client with it and enter the client ID '
                . 'in the connector settings.'
        );
    }
}
