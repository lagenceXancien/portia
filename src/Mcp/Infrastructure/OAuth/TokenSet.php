<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use SensitiveParameter;

/**
 * The tokens a sign-in produced.
 */
final class TokenSet
{
    /** Refresh this long before the access token expires. */
    private const LEEWAY_SECONDS = 60;

    public function __construct(
        #[SensitiveParameter]
        public readonly string $accessToken,
        #[SensitiveParameter]
        public readonly ?string $refreshToken,
        public readonly ?int $expiresAt,
        public readonly ?string $scope,
    ) {
    }

    /**
     * Read a token endpoint's response.
     *
     * @param array<string,mixed> $response
     * @param TokenSet|null $previous When refreshing: a server need not
     *  issue a new refresh token, and then the old one stays valid.
     * @param string|null $requestedScope The scope asked for, which was
     *  granted in full if the response does not say otherwise.
     * @throws OAuthException
     */
    public static function fromResponse(
        array $response,
        ?self $previous = null,
        ?string $requestedScope = null,
    ): self {
        $access = $response['access_token'] ?? null;

        if (!is_string($access) || $access === '' || strlen($access) > 16384) {
            throw new OAuthException('The authorization server returned no access token.');
        }

        // Only bearer tokens can be sent as the MCP specification requires;
        // a proof-of-possession token would be refused by the server.
        if (strcasecmp((string) ($response['token_type'] ?? ''), 'bearer') !== 0) {
            throw new OAuthException('The authorization server returned an unsupported kind of token.');
        }

        $refresh = $response['refresh_token'] ?? null;
        $expiresIn = $response['expires_in'] ?? null;

        if (is_string($expiresIn) && ctype_digit($expiresIn)) {
            // Some servers send the number as a string.
            $expiresIn = (int) $expiresIn;
        }

        $scope = $response['scope'] ?? null;

        return new self(
            $access,
            is_string($refresh) && $refresh !== '' ? $refresh : $previous?->refreshToken,
            is_int($expiresIn) && $expiresIn > 0 ? time() + $expiresIn : null,
            is_string($scope) && trim($scope) !== '' ? $scope : ($requestedScope ?? $previous?->scope),
        );
    }

    /**
     * @param array<array-key,mixed> $value
     */
    public static function fromArray(array $value): ?self
    {
        if (!is_string($value['access_token'] ?? null)) {
            return null;
        }

        return new self(
            $value['access_token'],
            is_string($value['refresh_token'] ?? null) ? $value['refresh_token'] : null,
            is_int($value['expires_at'] ?? null) ? $value['expires_at'] : null,
            is_string($value['scope'] ?? null) ? $value['scope'] : null,
        );
    }

    /** Whether the access token has expired, or is about to. */
    public function isExpiring(): bool
    {
        return $this->expiresAt !== null
            && $this->expiresAt <= time() + self::LEEWAY_SECONDS;
    }

    /** @return array{access_token:string,refresh_token:string|null,expires_at:int|null,scope:string|null} */
    public function toArray(): array
    {
        return [
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'expires_at' => $this->expiresAt,
            'scope' => $this->scope,
        ];
    }
}
