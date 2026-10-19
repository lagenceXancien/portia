<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth\Exceptions;

/**
 * The token endpoint did not issue a token. Carries the HTTP status and the
 * OAuth error code (RFC 6749 section 5.2) so callers can tell a request
 * that will never succeed from a server that is merely failing.
 */
class TokenRequestException extends OAuthException
{
    public function __construct(
        public readonly ?string $error,
        public readonly int $status = 400,
        string $message = 'The authorization server did not issue a token.',
    ) {
        parent::__construct($message);
    }

    /** The grant -- a code or a refresh token -- is invalid, used or revoked. */
    public function isInvalidGrant(): bool
    {
        return $this->error === 'invalid_grant';
    }

    /**
     * The server refused the request itself, so repeating it cannot help.
     * "invalid_grant" is what the specification prescribes for a refresh
     * token that is used up or revoked, but servers also answer with other
     * codes, or none; a 5xx or a network failure is not a refusal.
     */
    public function isRefusal(): bool
    {
        return $this->isInvalidGrant() || $this->status === 400 || $this->status === 401;
    }
}
