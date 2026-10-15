<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\OAuthStateEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Repositories\OAuthStateRepositoryInterface;
use Mcp\Domain\ValueObjects\AuthorizationContext;
use Mcp\Domain\ValueObjects\StateToken;
use Mcp\Infrastructure\Credentials\Credential;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\Exceptions\ClientIdRequiredException;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\OAuth\Exceptions\TokenRequestException;
use Mcp\Infrastructure\Secrets;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;
use User\Domain\Entities\UserEntity;

/**
 * Signs a user in to an MCP server: the OAuth 2.1 authorization code flow
 * with PKCE, as the MCP specification profiles it.
 *
 * {@see start()} sends the user to the authorization server;
 * {@see complete()} handles their return. Between the two, all that is kept
 * is a short-lived, single-use state record holding what the callback must
 * check -- nothing from the callback itself is trusted beyond the code.
 */
final class AuthorizationFlow
{
    public function __construct(
        private readonly MetadataDiscovery $discovery,
        private readonly ClientRegistrar $registrar,
        private readonly ClientMetadata $metadata,
        private readonly TokenClient $tokens,
        private readonly CredentialStore $credentials,
        private readonly Secrets $secrets,
        private readonly OAuthStateRepositoryInterface $states,
        private readonly ConnectionRepositoryInterface $connections,
    ) {
    }

    /**
     * Begin signing in.
     *
     * @param Challenge|null $challenge The server's challenge, if signing
     *  in follows a refused request. An "insufficient_scope" challenge asks
     *  for more access: the new scopes are added to those already granted.
     * @return string The authorization server's address to send the user
     *  to.
     * @throws ClientIdRequiredException
     * @throws OAuthException
     */
    public function start(ConnectionEntity $connection, ?Challenge $challenge = null): string
    {
        $connector = $connection->getConnector();

        if (!$connector->usesOAuth()) {
            throw new OAuthException('This connector does not use sign-in.');
        }

        $found = $this->discovery->discover($connector->getServerUrl(), $challenge);
        $server = $found->server;
        $client = $this->registrar->resolve($connector, $server);

        // A scope the server's refusal named is what that request needs;
        // otherwise the connector's own list, when it has one, rather than
        // everything the server offers.
        $scope = $challenge?->scope === null && $connector->getOAuthScopes()->value !== null
            ? $connector->getOAuthScopes()->value
            : $found->scope;

        if ($challenge?->isInsufficientScope()) {
            $scope = self::union($this->grantedScope($connection), $scope);
        }

        // Ask for a refresh token where the server offers them by scope, so
        // the user is not sent to sign in again every hour.
        if ($scope !== null && in_array('offline_access', $server->scopesSupported, true)) {
            $scope = self::union($scope, 'offline_access');
        }

        try {
            $context = new AuthorizationContext(
                $server->issuer,
                $server->tokenEndpoint,
                $client->clientId,
                $client->source,
                $client->authMethod,
                $this->metadata->redirectUri(),
                $found->resource,
                $scope,
                $server->issParameterSupported
            );

            $state = new OAuthStateEntity($connection, $context);
            $verifier = Pkce::verifier();
            $state->setCodeVerifier(
                $this->secrets->seal($verifier, $state->encryptionContext('code_verifier'))
            );
        } catch (InvalidValueException $e) {
            throw new OAuthException('The sign-in server\'s details are not usable.', 0, $e);
        } catch (CryptoException $e) {
            throw new OAuthException($e->getMessage(), 0, $e);
        }

        $this->states->add($state);
        $this->states->flush();

        $query = array_filter([
            'response_type' => 'code',
            'client_id' => (string) $client->clientId->value,
            'redirect_uri' => $context->redirectUri()->value,
            'scope' => $scope,
            'state' => $state->getState()->value,
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
            'resource' => ResourceIndicator::sendsTo($server->authorizationEndpoint) ? $found->resource : null,
        ] + self::refreshTokenParameters($server->issuer->value), static fn (?string $value): bool => $value !== null);

        return $server->authorizationEndpoint
            . (str_contains($server->authorizationEndpoint, '?') ? '&' : '?')
            . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Google issues refresh tokens only when asked on the sign-in address,
     * not through an offline_access scope; without one the member would be
     * sent to sign in again every hour.
     *
     * @return array<string,string>
     */
    private static function refreshTokenParameters(string $issuer): array
    {
        return parse_url($issuer, PHP_URL_HOST) === 'accounts.google.com'
            ? ['access_type' => 'offline', 'prompt' => 'consent']
            : [];
    }

    /**
     * Finish signing in, from the parameters the user returned with.
     *
     * @param UserEntity $user Whoever is signed in to this site now. It must
     *  be the user who started: otherwise a link crafted by one person could
     *  attach their account to someone else's connection.
     * @param array<string,mixed> $query
     * @return ConnectionEntity The connection, with its new tokens saved.
     *  Its tools are not listed yet.
     * @throws OAuthException
     */
    public function complete(UserEntity $user, array $query): ConnectionEntity
    {
        $expired = new OAuthException(
            'This sign-in link has expired or was already used. Start signing in again.'
        );

        try {
            $state = $this->states->ofState(new StateToken((string) ($query['state'] ?? '')));
        } catch (InvalidValueException) {
            throw $expired;
        }

        if ($state === null) {
            throw $expired;
        }

        $connection = $state->getConnection();
        $context = $state->getContext();
        $codeVerifier = $state->getCodeVerifier();
        $isExpired = $state->isExpired();

        // Single use, whatever happens next.
        $this->states->remove($state);
        $this->states->flush();

        if ($isExpired || !$connection->getUser()->getId()->equals($user->getId())) {
            throw $expired;
        }

        // RFC 9207: a response naming another issuer may be an attempt to
        // have a code from one server sent to another. Checked before
        // anything else in the response is looked at, errors included.
        $iss = $query['iss'] ?? null;

        if (
            (is_string($iss) && $iss !== $context->issuer()->value)
            || ($iss === null && $context->issRequired())
            || ($iss !== null && !is_string($iss))
        ) {
            throw new OAuthException('The sign-in response came from an unexpected server.');
        }

        if (isset($query['error'])) {
            throw new OAuthException(
                $query['error'] === 'access_denied'
                    ? 'Sign-in was cancelled.'
                    : 'The sign-in server could not complete the sign-in.'
            );
        }

        $code = $query['code'] ?? null;

        if (!is_string($code) || $code === '') {
            throw new OAuthException('The sign-in server returned no authorization code.');
        }

        try {
            $verifier = $this->secrets->open($codeVerifier, $state->encryptionContext('code_verifier'));
        } catch (CryptoException) {
            $verifier = null;
        }

        if ($verifier === null) {
            // Without the verifier the code cannot be proven to be ours.
            throw $expired;
        }

        $client = $this->registrar->recall($context, $connection->getConnector());

        try {
            $tokens = $this->tokens->exchange($context, $client, $code, $verifier);
        } catch (TokenRequestException $e) {
            throw new OAuthException(
                $e->isInvalidGrant()
                    ? 'The sign-in could not be completed. Start signing in again.'
                    : 'The sign-in server did not issue a token.',
                0,
                $e
            );
        }

        try {
            $credential = $this->credentials->read($connection);
        } catch (SignInRequiredException) {
            $credential = new Credential();
        }

        try {
            $this->credentials->write($connection, $credential->withTokens($context, $tokens));
        } catch (CryptoException $e) {
            throw new OAuthException($e->getMessage(), 0, $e);
        }

        // Ready once its tools have been listed with the new token, which
        // is the caller's next step.
        $this->connections->flush();

        return $connection;
    }

    /**
     * The scope the user's current tokens were granted, if signed in.
     */
    private function grantedScope(ConnectionEntity $connection): ?string
    {
        try {
            return $this->credentials->read($connection)->tokens?->scope;
        } catch (SignInRequiredException) {
            return null;
        }
    }

    private static function union(?string ...$scopes): ?string
    {
        $all = [];

        foreach ($scopes as $scope) {
            foreach (preg_split('/\s+/', trim((string) $scope)) ?: [] as $item) {
                if ($item !== '') {
                    $all[$item] = true;
                }
            }
        }

        return $all === [] ? null : implode(' ', array_keys($all));
    }
}
