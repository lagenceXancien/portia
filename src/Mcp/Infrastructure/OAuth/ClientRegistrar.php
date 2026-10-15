<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\OAuth;

use DateTimeImmutable;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Entities\OAuthClientEntity;
use Mcp\Domain\Repositories\OAuthClientRepositoryInterface;
use Mcp\Domain\ValueObjects\AuthorizationContext;
use Mcp\Domain\ValueObjects\ClientAuthMethod;
use Mcp\Domain\ValueObjects\ClientId;
use Mcp\Domain\ValueObjects\OAuthClientMode;
use Mcp\Domain\ValueObjects\OAuthClientSource;
use Mcp\Infrastructure\OAuth\Exceptions\ClientIdRequiredException;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\Secrets;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;

/**
 * Decides which client identity to sign in with, and finds it again later.
 *
 * In the order the MCP specification gives: a client entered on the
 * connector; this site's metadata document, where the authorization server
 * accepts one; a registration made automatically; failing all three, the
 * user is asked to register a client by hand.
 */
final class ClientRegistrar
{
    public function __construct(
        private readonly OAuthHttp $http,
        private readonly ClientMetadata $metadata,
        private readonly OAuthClientRepositoryInterface $clients,
        private readonly Secrets $secrets,
    ) {
    }

    /**
     * The client to start a sign-in with, registering one if need be.
     *
     * @throws ClientIdRequiredException
     * @throws OAuthException
     */
    public function resolve(
        ConnectorEntity $connector,
        AuthorizationServerMetadata $server,
    ): ClientCredentials {
        if ($connector->getOAuthClientMode() === OAuthClientMode::MANUAL) {
            return $this->manual($connector, $server->authMethodsSupported);
        }

        $document = $this->metadata->documentUrl();

        if ($server->metadataDocumentSupported && $document !== null) {
            return new ClientCredentials(
                new ClientId($document),
                OAuthClientSource::METADATA_DOCUMENT
            );
        }

        if ($server->registrationEndpoint !== null) {
            return $this->registered($server);
        }

        throw new ClientIdRequiredException();
    }

    /**
     * The client a sign-in was started with, to finish it or to refresh the
     * tokens it produced.
     *
     * @throws SignInRequiredException The client is gone or has changed
     *  since: tokens issued to it cannot be used with another.
     * @throws OAuthException
     */
    public function recall(
        AuthorizationContext $context,
        ConnectorEntity $connector,
    ): ClientCredentials {
        $clientId = $context->clientId();

        switch ($context->clientSource()) {
            case OAuthClientSource::METADATA_DOCUMENT:
                return new ClientCredentials($clientId, OAuthClientSource::METADATA_DOCUMENT);

            case OAuthClientSource::MANUAL:
                if (
                    $connector->getOAuthClientMode() !== OAuthClientMode::MANUAL
                    || $connector->getOAuthClientId()->value !== $clientId->value
                ) {
                    throw new SignInRequiredException();
                }

                return new ClientCredentials(
                    $clientId,
                    OAuthClientSource::MANUAL,
                    $context->clientAuth(),
                    $this->open(fn () => $this->secrets->open(
                        $connector->getOAuthClientSecret(),
                        $connector->encryptionContext('oauth_client_secret')
                    ))
                );

            case OAuthClientSource::REGISTRATION:
                $client = $this->clients->ofIssuer($context->issuer());

                if ($client === null || $client->getClientId()->value !== $clientId->value) {
                    throw new SignInRequiredException();
                }

                return $this->credentialsOf($client);
        }
    }

    /**
     * @param list<string> $authMethods
     * @throws OAuthException
     */
    private function manual(ConnectorEntity $connector, array $authMethods): ClientCredentials
    {
        $secret = $this->open(fn () => $this->secrets->open(
            $connector->getOAuthClientSecret(),
            $connector->encryptionContext('oauth_client_secret')
        ));

        return new ClientCredentials(
            $connector->getOAuthClientId(),
            OAuthClientSource::MANUAL,
            $secret === null ? ClientAuthMethod::NONE : ClientAuthMethod::forSecret($authMethods),
            $secret
        );
    }

    /**
     * @throws OAuthException
     */
    private function registered(AuthorizationServerMetadata $server): ClientCredentials
    {
        $redirectUri = $this->metadata->redirectUri();
        $client = $this->clients->ofIssuer($server->issuer);

        if ($client !== null && $client->isUsableFor($redirectUri)) {
            try {
                return $this->credentialsOf($client);
            } catch (SignInRequiredException) {
                // The secret can no longer be read; register afresh.
            }
        }

        [$status, $body] = $this->http->postJson(
            (string) $server->registrationEndpoint,
            $this->metadata->registration()
        );

        if (($status !== 200 && $status !== 201) || !is_string($body['client_id'] ?? null)) {
            throw new OAuthException(
                'The sign-in server refused to register this site as a client. '
                    . 'Register an OAuth client with it and enter the client ID '
                    . 'in the connector settings.'
            );
        }

        $secret = is_string($body['client_secret'] ?? null) && $body['client_secret'] !== ''
            ? $body['client_secret']
            : null;
        $method = ClientAuthMethod::tryFrom((string) ($body['token_endpoint_auth_method'] ?? ''))
            ?? ($secret === null ? ClientAuthMethod::NONE : ClientAuthMethod::CLIENT_SECRET_BASIC);
        $expiresAt = is_int($body['client_secret_expires_at'] ?? null) && $body['client_secret_expires_at'] > 0
            ? (new DateTimeImmutable())->setTimestamp($body['client_secret_expires_at'])
            : null;

        try {
            $clientId = new ClientId($body['client_id']);
            $client ??= new OAuthClientEntity($server->issuer, $redirectUri, $clientId);
            $client->register(
                $redirectUri,
                $clientId,
                $this->secrets->seal($secret, $client->encryptionContext('client_secret')),
                $method,
                $expiresAt
            );
        } catch (InvalidValueException $e) {
            throw new OAuthException('The sign-in server returned an unusable client registration.', 0, $e);
        } catch (CryptoException $e) {
            throw new OAuthException($e->getMessage(), 0, $e);
        }

        $this->clients->add($client);
        $this->clients->flush();

        return new ClientCredentials($clientId, OAuthClientSource::REGISTRATION, $method, $secret);
    }

    /**
     * @throws SignInRequiredException
     */
    private function credentialsOf(OAuthClientEntity $client): ClientCredentials
    {
        return new ClientCredentials(
            $client->getClientId(),
            OAuthClientSource::REGISTRATION,
            $client->getAuthMethod(),
            $this->open(fn () => $this->secrets->open(
                $client->getClientSecret(),
                $client->encryptionContext('client_secret')
            ))
        );
    }

    /**
     * @param callable():(string|null) $open
     * @throws SignInRequiredException
     */
    private function open(callable $open): ?string
    {
        try {
            return $open();
        } catch (CryptoException) {
            throw new SignInRequiredException(
                'The stored OAuth client secret can no longer be read. '
                    . 'Enter it again in the connector settings.'
            );
        }
    }
}
