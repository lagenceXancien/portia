<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use Mcp\Domain\ValueObjects\AuthorizationContext;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\TokenRequestException;
use SensitiveParameter;

/**
 * Requests tokens from an authorization server's token endpoint.
 *
 * Every request names the MCP server the token is for (the RFC 8707
 * "resource" parameter), whether or not the authorization server supports
 * it, as the MCP specification requires: that is what stops a token issued
 * for one server being accepted by another.
 */
final class TokenClient
{
    public function __construct(
        private readonly OAuthHttp $http,
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
    ) {
    }

    /**
     * Exchange an authorization code.
     *
     * @throws TokenRequestException
     * @throws OAuthException
     */
    public function exchange(
        AuthorizationContext $context,
        ClientCredentials $client,
        #[SensitiveParameter]
        string $code,
        #[SensitiveParameter]
        string $codeVerifier,
    ): TokenSet {
        return TokenSet::fromResponse(
            $this->request($context, $client, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $context->redirectUri()->value,
                'code_verifier' => $codeVerifier,
            ]),
            null,
            $context->scope()
        );
    }

    /**
     * Swap a refresh token for a new access token.
     *
     * @throws TokenRequestException
     * @throws OAuthException
     */
    public function refresh(
        AuthorizationContext $context,
        ClientCredentials $client,
        TokenSet $tokens,
    ): TokenSet {
        if ($tokens->refreshToken === null) {
            throw new TokenRequestException('invalid_grant');
        }

        return TokenSet::fromResponse(
            $this->request($context, $client, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $tokens->refreshToken,
            ]),
            $tokens
        );
    }

    /**
     * @param array<string,string> $fields
     * @return array<string,mixed>
     * @throws TokenRequestException
     * @throws OAuthException
     */
    private function request(
        AuthorizationContext $context,
        ClientCredentials $client,
        array $fields,
    ): array {
        [$auth, $headers] = $client->tokenRequestAuth();

        [$status, $body] = $this->http->postForm(
            $context->tokenEndpoint(),
            $fields + $auth + (ResourceIndicator::sendsTo($context->tokenEndpoint()) ? ['resource' => $context->resource()] : []),
            $headers
        );

        if ($status === 200 && $body !== null) {
            return $body;
        }

        $error = $body['error'] ?? null;

        // Avatawork (k11): the server's own words, without them a refused
        // sign-in cannot be diagnosed. Codes and descriptions carry no token.
        $this->logger?->warning('OAuth token request refused.', [
            'endpoint' => $context->tokenEndpoint(),
            'status' => $status,
            'error' => is_string($error) ? substr($error, 0, 64) : null,
            'description' => is_string($body['error_description'] ?? null)
                ? substr(preg_replace('/\s+/', ' ', $body['error_description']) ?? '', 0, 400)
                : null,
        ]);

        throw new TokenRequestException(
            is_string($error) && preg_match('/^[a-z_]{1,64}$/', $error) ? $error : null,
            $status
        );
    }
}
