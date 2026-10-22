<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Identity;

use Easy\Container\Attributes\Inject;
use Microsoft\Application\Security\MicrosoftClientCredentialProviderInterface;
use Microsoft\Application\Security\MicrosoftOidcClaims;
use Microsoft\Application\Security\MicrosoftOidcClaimsValidator;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\Exceptions\InvalidCodeException;
use User\Infrastructure\SSO\FederatedIdentityProfile;
use User\Infrastructure\SSO\IdentityProviderHelper;
use User\Infrastructure\SSO\IdentityProviderInterface;
use User\Infrastructure\SSO\OAuthTransaction;

/** Microsoft is a normal Avatawork sign-in provider. */
final class MicrosoftSsoIdentityProvider implements IdentityProviderInterface
{
    public function __construct(
        private IdentityProviderHelper $helper,
        private MicrosoftClientCredentialProviderInterface $credentials,
        private MicrosoftOidcClaimsValidator $claimsValidator,
        private ?LoggerInterface $logger = null,
        #[Inject('option.microsoft.sso.client_id')]
        private ?string $clientId = null,
        private ?\Microsoft\Application\Identity\MicrosoftGroupRoles $groupRoles = null,
    ) {
    }

    public function getName(): string
    {
        return 'Microsoft';
    }

    public function getIconSrc(): string
    {
        return 'assets/icons/microsoft.svg';
    }

    public function isOpenIdConnect(): bool
    {
        return true;
    }

    public function supportsAccountLinking(): bool
    {
        return true;
    }

    public function getAuthUrl(OAuthTransaction $transaction): UriInterface
    {
        $isProductLogin = in_array($transaction->intent, [
            OAuthTransaction::INTENT_LOGIN,
            OAuthTransaction::INTENT_LINK,
        ], true);
        $isWorkspaceSetup = $transaction->intent === OAuthTransaction::INTENT_WORKSPACE_MICROSOFT_SETUP;
        $isEnterpriseOnboarding = $transaction->intent === OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING;

        if (!$isProductLogin && $transaction->expectedWorkspaceId === null) {
            throw new RuntimeException('Microsoft workspace setup requires a workspace binding.');
        }
        if ($isEnterpriseOnboarding && $transaction->expectedTenantId === null) {
            throw new RuntimeException('Microsoft onboarding requires a tenant binding.');
        }

        $tenant = $isProductLogin || $isWorkspaceSetup
            ? 'organizations'
            : $transaction->expectedTenantId?->value;
        if ($tenant === null) {
            throw new RuntimeException('Microsoft authorization tenant is unavailable.');
        }

        return $this->helper->generateAuthUrl(
            'microsoft',
            'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/authorize',
            $this->clientId,
            'openid profile email',
            $transaction,
            $isEnterpriseOnboarding
                ? ['prompt' => 'login', 'max_age' => '300']
                : ['prompt' => 'select_account'],
        );
    }

    /** @param array<string,mixed> $params */
    public function getUser(string $code, OAuthTransaction $transaction, array $params = []): UserEntity
    {
        if (
            !in_array($transaction->intent, [OAuthTransaction::INTENT_LOGIN, OAuthTransaction::INTENT_LINK], true)
            || $transaction->expectedTenantId !== null
            || $transaction->expectedWorkspaceId !== null
        ) {
            throw new InvalidCodeException($code);
        }

        try {
            $claims = $this->exchangeAndValidateClaims(
                $code,
                $transaction,
                'organizations',
                null,
                false,
            );
        } catch (Throwable $exception) {
            $this->metric('rejected', 'token_validation', $transaction);
            throw $exception;
        }

        $email = $this->validatedContactEmail($claims);
        [$firstName, $lastName] = $this->profileNames($claims);
        $subject = strtolower($claims->tenantId->value . ':' . $claims->objectId->value);
        $user = $this->helper->resolveUser(
            'microsoft',
            new FederatedIdentityProfile($subject, $email, $firstName, $lastName, false),
            $transaction,
            $params,
        );
        $this->metric('accepted', 'success', $transaction);
        // The member's Microsoft groups set their role in the workspaces that bound groups (trou n°4).
        $this->groupRoles?->atSignIn($user, $claims->tenantId->value, $claims->objectId->value);

        return $user;
    }

    /** Owner setup/onboarding only; never used to create a login session. */
    public function authenticateClaims(
        string $code,
        OAuthTransaction $transaction,
    ): MicrosoftOidcClaims {
        $isWorkspaceSetup = $transaction->intent === OAuthTransaction::INTENT_WORKSPACE_MICROSOFT_SETUP;
        if (
            (!$isWorkspaceSetup && $transaction->expectedTenantId === null)
            || $transaction->expectedWorkspaceId === null
        ) {
            throw new InvalidCodeException($code);
        }

        $tenant = $isWorkspaceSetup
            ? 'organizations'
            : $transaction->expectedTenantId?->value;
        if ($tenant === null) {
            throw new InvalidCodeException($code);
        }

        return $this->exchangeAndValidateClaims(
            $code,
            $transaction,
            $tenant,
            $transaction->expectedTenantId,
            true,
        );
    }

    private function exchangeAndValidateClaims(
        string $code,
        OAuthTransaction $transaction,
        string $tenant,
        ?MicrosoftTenantId $expectedTenant,
        bool $requireAdmissionRole,
    ): MicrosoftOidcClaims {
        if (
            $transaction->nonce === null
            || $this->clientId === null
            || trim($this->clientId) === ''
        ) {
            throw new InvalidCodeException($code);
        }

        $tokenEndpoint = 'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/token';
        $tokens = $this->helper->exchangeCodeWithClientAuthentication(
            'microsoft',
            $tokenEndpoint,
            $this->clientId,
            $this->credentials->parameters($this->clientId, $tokenEndpoint),
            $code,
            $transaction,
        );
        if ($tokens->idToken === null) {
            throw new InvalidCodeException($code);
        }

        return $this->claimsValidator->validate(
            $tokens->idToken,
            $this->clientId,
            $transaction->nonce,
            $expectedTenant,
            $requireAdmissionRole,
        );
    }

    private function validatedContactEmail(MicrosoftOidcClaims $claims): string
    {
        foreach ([$claims->email, $claims->preferredUsername] as $candidate) {
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                return mb_strtolower(trim($candidate));
            }
        }

        // Email is contact data only, never the Microsoft identity key.
        throw new InvalidCodeException('microsoft_contact_email_missing');
    }

    /** @return array{string,string} */
    private function profileNames(MicrosoftOidcClaims $claims): array
    {
        $firstName = trim((string) $claims->givenName);
        $lastName = trim((string) $claims->familyName);
        if ($firstName !== '' && $lastName !== '') {
            return [mb_substr($firstName, 0, 255), mb_substr($lastName, 0, 255)];
        }

        $parts = preg_split('/\s+/u', trim((string) $claims->displayName), 2) ?: [];
        $firstName = $firstName !== '' ? $firstName : trim((string) ($parts[0] ?? 'Microsoft'));
        $lastName = $lastName !== '' ? $lastName : trim((string) ($parts[1] ?? 'User'));

        return [mb_substr($firstName, 0, 255), mb_substr($lastName, 0, 255)];
    }

    private function metric(string $result, string $reason, OAuthTransaction $transaction): void
    {
        $tenant = $transaction->expectedTenantId?->value ?? 'organizations';
        $this->logger?->info('microsoft_sso_result_total', [
            'metric' => 'microsoft_sso_result_total',
            'result' => $result,
            'reason' => $reason,
            'tenant_ref' => substr(hash('sha256', $tenant), 0, 12),
        ]);
    }
}
