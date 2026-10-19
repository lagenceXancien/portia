<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Credentials;

use JsonException;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\ValueObjects\AuthMode;
use Mcp\Domain\ValueObjects\StateMessage;
use Mcp\Infrastructure\Client\Endpoint;
use Mcp\Infrastructure\OAuth\ClientRegistrar;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\OAuth\Exceptions\TokenRequestException;
use Mcp\Infrastructure\OAuth\TokenClient;
use Mcp\Infrastructure\OAuth\TokenSet;
use Mcp\Infrastructure\Secrets;
use Shared\Domain\ValueObjects\Ciphertext;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;

/**
 * Reads and writes a connection's encrypted credential, and turns it into
 * what a request to the server carries -- refreshing the access token
 * first when it is about to expire.
 *
 * The only place a connection's credential is decrypted.
 */
final class CredentialStore
{
    public function __construct(
        private readonly Secrets $secrets,
        private readonly TokenClient $tokens,
        private readonly ClientRegistrar $registrar,
        private readonly ConnectionRepositoryInterface $connections,
    ) {
    }

    /**
     * @throws SignInRequiredException The credential can no longer be
     *  decrypted: the key is missing or was changed.
     */
    public function read(ConnectionEntity $connection): Credential
    {
        try {
            $json = $this->secrets->open(
                $connection->getCredential(),
                $connection->encryptionContext('credential')
            );
        } catch (CryptoException) {
            throw new SignInRequiredException(
                'The saved credentials for this connector can no longer be read. '
                    . 'Connect again to keep using it.'
            );
        }

        return $json === null ? new Credential() : Credential::fromJson($json);
    }

    /**
     * Encrypt a credential onto the connection. Saved with the next flush.
     *
     * @throws CryptoException No encryption key is configured.
     */
    public function write(ConnectionEntity $connection, Credential $credential): void
    {
        try {
            $json = $credential->toJson();
        } catch (JsonException $e) {
            throw new OAuthException('The credentials could not be saved.', 0, $e);
        }

        $connection->setCredential($this->secrets->seal(
            $json,
            $connection->encryptionContext('credential')
        ));
    }

    /**
     * Where and how to reach the connection's server.
     *
     * @param bool $refresh Refresh the access token even if it has not
     *  expired -- after the server refused it.
     * @throws SignInRequiredException The user has to sign in (again). The
     *  connection has been marked as needing it.
     * @throws OAuthException Refreshing failed for a reason that may pass;
     *  the tokens are kept.
     */
    public function endpoint(ConnectionEntity $connection, bool $refresh = false): Endpoint
    {
        try {
            $credential = $this->read($connection);
        } catch (SignInRequiredException $e) {
            $this->signOut($connection, $e);
        }

        $connector = $connection->getConnector();
        $headers = $this->declared(
            $connection,
            $this->sharedHeaders($connector) + $credential->headers
        );

        if ($connector->usesOAuth()) {
            if ($credential->isSignedIn()) {
                $tokens = $refresh || $credential->tokens?->isExpiring()
                    ? $this->refresh($connection, $credential)
                    : $credential->tokens;

                $headers['Authorization'] = 'Bearer ' . $tokens?->accessToken;
            } elseif ($connector->getAuthMode() === AuthMode::OAUTH) {
                // Signing in on demand means trying without a token first.
                throw new SignInRequiredException();
            }
        }

        return new Endpoint($connector->getServerUrl(), $headers);
    }

    /**
     * Forget the user's tokens, keeping their header values.
     */
    public function signOut(ConnectionEntity $connection, SignInRequiredException $reason): never
    {
        try {
            $this->write($connection, $this->read($connection)->withoutTokens());
        } catch (SignInRequiredException | CryptoException) {
            // Unreadable: nothing worth keeping.
            $connection->setCredential(new Ciphertext());
        }

        $connection->markNeedsAuth(new StateMessage($reason->getMessage()));
        $this->connections->flush();

        throw $reason;
    }

    /**
     * @throws SignInRequiredException
     * @throws OAuthException
     */
    private function refresh(ConnectionEntity $connection, Credential $credential): TokenSet
    {
        $context = $credential->context;
        $tokens = $credential->tokens;

        if ($context === null || $tokens === null) {
            $this->signOut($connection, new SignInRequiredException());
        }

        try {
            $fresh = $this->tokens->refresh(
                $context,
                $this->registrar->recall($context, $connection->getConnector()),
                $tokens
            );
        } catch (SignInRequiredException $e) {
            $this->signOut($connection, $e);
        } catch (TokenRequestException $e) {
            if (!$e->isRefusal()) {
                // The server is failing; the tokens may work again later.
                throw $e;
            }

            // A server that rotates refresh tokens refuses the old one once
            // it has been used -- possibly by another request that refreshed
            // first. If so, that request saved the new tokens.
            $this->connections->reload($connection);
            $latest = $this->read($connection)->tokens;

            if ($latest !== null && $latest->refreshToken !== $tokens->refreshToken) {
                return $latest;
            }

            $this->signOut($connection, new SignInRequiredException());
        }

        // Saved at once: a rotated refresh token that is lost cannot be
        // used again, and the user would have to sign in.
        $this->write($connection, $credential->withTokens($context, $fresh));
        $this->connections->flush();

        return $fresh;
    }

    /**
     * Only the headers the connector declares now. Values saved for a
     * header since removed from its definition are not sent.
     *
     * @param array<string,string> $headers
     * @return array<string,string>
     */
    private function declared(ConnectionEntity $connection, array $headers): array
    {
        $names = [];

        foreach ($connection->getConnector()->getHeaderSpecs()->all() as $spec) {
            $names[strtolower($spec['name'])] = true;
        }

        return array_filter(
            $headers,
            static fn (string $name): bool => isset($names[strtolower($name)]),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * The headers the administrator gave a shared value, which users need
     * not -- and cannot -- fill in themselves. Names only; they are not
     * secret.
     *
     * @return list<string>
     */
    public function sharedHeaderNames(ConnectorEntity $connector): array
    {
        try {
            return array_keys($this->sharedHeaders($connector));
        } catch (OAuthException) {
            return [];
        }
    }

    /**
     * Header values the administrator set on a connector, sent for every
     * user -- and when reading its tool preview, before anyone connects.
     *
     * @return array<string,string>
     * @throws OAuthException The values can no longer be decrypted.
     */
    public function sharedHeaders(ConnectorEntity $connector): array
    {
        try {
            $json = $this->secrets->open(
                $connector->getSharedCredential(),
                $connector->encryptionContext('shared_credential')
            );
        } catch (CryptoException) {
            throw new OAuthException(
                'The connector\'s saved credentials can no longer be read. '
                    . 'An administrator needs to enter them again.'
            );
        }

        return $json === null ? [] : Credential::fromJson($json)->headers;
    }
}
