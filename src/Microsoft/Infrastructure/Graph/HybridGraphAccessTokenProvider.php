<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Graph\GraphAccessTokenProviderInterface;
use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\MicrosoftTokenEndpointException;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Microsoft\Application\Security\SensitiveTokenLease;
use Microsoft\Application\Security\TokenVaultInterface;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\GraphScopeSet;

final class HybridGraphAccessTokenProvider implements GraphAccessTokenProviderInterface
{
    /** @var array<string, array{token:string,expires_at:int,authorization:string}> */
    private array $cache = [];

    public function __construct(
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private DelegatedCredentialRepositoryInterface $credentials,
        private TokenVaultInterface $vault,
        private MicrosoftTokenEndpointInterface $endpoint,
        private GraphClientAssertionProviderInterface $assertions,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function tokenFor(GraphSecurityContext $context): SensitiveTokenLease
    {
        // Cached tokens never bypass connection, identity or consent revocation.
        $key = $this->cacheKey($context);
        $connection = $this->connections->findForWorkspaceAndId(
            $context->workspaceId,
            $context->connectionId,
        );
        if ($connection === null || !$connection->isActive() || !$connection->getTenantId()->equals($context->tenantId)) {
            unset($this->cache[$key]);
            throw new GraphClientException('GRAPH_CONNECTION_UNAVAILABLE', 'Microsoft connection is unavailable.');
        }
        $expectedClientId = $context->mode === GraphAccessMode::SERVICE
            ? $connection->getServiceClientId()
            : $connection->getDelegatedClientId();
        if ($expectedClientId === null || !$expectedClientId->equals($context->clientId)) {
            unset($this->cache[$key]);
            throw new GraphClientException('GRAPH_APPLICATION_MISMATCH', 'Microsoft application configuration is invalid.');
        }

        $credential = null;
        $authorization = $connection->getConsentVersion() . ':' . $connection->getAuthzVersion();
        if ($context->mode === GraphAccessMode::DELEGATED) {
            $identity = $this->identities->findForWorkspaceConnectionAndObject(
                $context->workspaceId,
                $connection,
                $context->identityObjectId ?? throw new GraphClientException(
                    'GRAPH_IDENTITY_REQUIRED',
                    'Microsoft identity is required.',
                ),
            );
            if ($identity === null || !$identity->isActive()) {
                unset($this->cache[$key]);
                throw new GraphClientException('GRAPH_IDENTITY_UNAVAILABLE', 'Microsoft identity is unavailable.');
            }
            $credential = $this->credentials->findForWorkspaceIdentityAndApplication(
                $context->workspaceId,
                $connection,
                $identity,
                $context->clientId,
            );
            if ($credential === null || !$credential->isUsable()) {
                unset($this->cache[$key]);
                throw new GraphClientException('REAUTH_REQUIRED', 'Microsoft authorization must be renewed.');
            }
            $authorization .= ':' . $identity->getAuthzVersion() . ':' . $credential->getCredentialVersion();
        }

        $cached = $this->cache[$key] ?? null;
        if (
            $cached !== null
            && $cached['expires_at'] > time() + 120
            && hash_equals($authorization, $cached['authorization'])
        ) {
            return new SensitiveTokenLease($cached['token']);
        }
        unset($this->cache[$key]);

        $tokenUrl = 'https://login.microsoftonline.com/' . $context->tenantId->value . '/oauth2/v2.0/token';
        $assertion = $this->assertions->assertionFor(
            $context->mode,
            $context->tenantId,
            $context->clientId,
            $tokenUrl,
        );

        if ($context->mode === GraphAccessMode::SERVICE) {
            try {
                $result = $this->endpoint->acquireApplication(
                    $context->tenantId,
                    $context->clientId,
                    $assertion,
                );
            } catch (MicrosoftTokenEndpointException $error) {
                throw new GraphClientException(
                    $error->publicCode,
                    'Microsoft service authorization is unavailable.',
                    $error->publicCode === 'TOKEN_ENDPOINT_UNAVAILABLE' ? 503 : 502,
                );
            }
        } else {
            // Each refresh rotates the refresh token and bumps the credential
            // version the secret is bound to. Two processes refreshing at once
            // (the access warm-up cron and a chat request) left the loser unable
            // to decrypt: every SharePoint check failed from 26/09 to 02/10.
            $release = $this->lockCredential((string) $credential->getId());
            try {
                try {
                    $result = $this->vault->retrieveForUse($context->workspaceId, $credential)->use(
                        fn (string $refreshToken) => $this->endpoint->refreshDelegated(
                            $context->tenantId,
                            $context->clientId,
                            $assertion,
                            $refreshToken,
                            GraphScopeSet::delegated(),
                        ),
                    );
                } catch (MicrosoftTokenEndpointException $error) {
                    if (in_array($error->publicCode, ['REAUTH_REQUIRED', 'CONSENT_REQUIRED'], true)) {
                        $credential->requireReauthentication();
                        $this->vault->destroy($context->workspaceId, $credential);
                        $this->entityManager->flush();
                    }
                    throw new GraphClientException(
                        $error->publicCode,
                        match ($error->publicCode) {
                            'TOKEN_ENDPOINT_UNAVAILABLE' => 'Microsoft token endpoint is unavailable.',
                            'REAUTH_REQUIRED', 'CONSENT_REQUIRED' => 'Microsoft authorization must be renewed.',
                            default => 'Microsoft token endpoint rejected the request.',
                        },
                    );
                }
                if (!GraphScopeSet::acceptsDelegatedTokenScopes($result->scopes)) {
                    $credential->requireReauthentication();
                    $this->vault->destroy($context->workspaceId, $credential);
                    $this->entityManager->flush();
                    throw new GraphClientException('GRAPH_SCOPE_INSUFFICIENT', 'Microsoft permission is missing or insufficient.');
                }
                if ($result->refreshToken !== null) {
                    $this->vault->rotate(
                        $context->workspaceId,
                        $credential,
                        $result->refreshToken,
                        $result->expiresAt,
                    );
                }
                // retrieveForUse() reloads the credential: always re-key the cache.
                $authorization = $connection->getConsentVersion() . ':' . $connection->getAuthzVersion()
                    . ':' . $identity->getAuthzVersion() . ':' . $credential->getCredentialVersion();
            } finally {
                $release();
            }
        }

        // Microsoft Graph owns the access-token format and validation. It may
        // issue opaque/encrypted tokens. Use trusted token-endpoint metadata,
        // never parse Graph tokens as JWTs or use their claims for authorization.
        // https://learn.microsoft.com/en-us/entra/identity-platform/access-tokens
        if (trim($result->accessToken) === '' || $result->expiresAt->getTimestamp() < time() + 60) {
            throw new GraphClientException('GRAPH_TOKEN_INVALID', 'Microsoft returned an invalid access token.');
        }
        $this->cache[$key] = [
            'token' => $result->accessToken,
            'expires_at' => $result->expiresAt->getTimestamp(),
            'authorization' => $authorization,
        ];

        return new SensitiveTokenLease($result->accessToken);
    }

    /** @return \Closure(): void releases the lock */
    private function lockCredential(string $credentialId): \Closure
    {
        $db = $this->entityManager->getConnection();
        if (!$db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform) {
            return static function (): void {};
        }
        $name = 'ms-delegated-refresh-' . $credentialId;
        // ponytail: 15 s covers one token-endpoint round trip; on timeout we
        // proceed unlocked, which only brings back the old race, never a hang.
        $locked = (int) $db->fetchOne('SELECT GET_LOCK(?, 15)', [$name]) === 1;

        return static function () use ($db, $name, $locked): void {
            if ($locked) {
                $db->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
            }
        };
    }

    public function invalidate(GraphSecurityContext $context): void
    {
        unset($this->cache[$this->cacheKey($context)]);
    }

    private function cacheKey(GraphSecurityContext $context): string
    {
        return implode(':', [
            (string) $context->workspaceId,
            (string) $context->connectionId,
            $context->tenantId->value,
            $context->clientId->value,
            $context->mode->value,
            $context->identityObjectId?->value ?? '-',
        ]);
    }

    /** @return array{cache:string} */
    public function __debugInfo(): array
    {
        return ['cache' => '[redacted]'];
    }
}
