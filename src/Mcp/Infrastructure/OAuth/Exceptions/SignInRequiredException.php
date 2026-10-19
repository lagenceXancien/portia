<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth\Exceptions;

use Mcp\Infrastructure\OAuth\Challenge;

/**
 * The connection has no usable token and the user has to sign in again:
 * never signed in, the refresh token was refused, or the stored credentials
 * can no longer be decrypted.
 *
 * Carries the server's challenge when a refusal prompted it, so signing in
 * again asks for the scopes the server said it needs.
 */
class SignInRequiredException extends OAuthException
{
    public function __construct(
        string $message = 'Sign in to this connector again to keep using it.',
        public readonly ?Challenge $challenge = null,
    ) {
        parent::__construct($message);
    }
}
