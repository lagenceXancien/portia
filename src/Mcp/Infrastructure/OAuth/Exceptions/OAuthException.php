<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth\Exceptions;

use RuntimeException;

/**
 * Signing in to a server could not be started or finished.
 *
 * The message is written for the person signing in and never carries a
 * token, a secret, or text the authorization server chose -- a server's
 * error description is attacker-controlled and stays out of it.
 */
class OAuthException extends RuntimeException
{
}
