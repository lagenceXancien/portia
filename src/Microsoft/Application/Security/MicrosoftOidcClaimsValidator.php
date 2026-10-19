<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

use DateTimeImmutable;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Throwable;

final class MicrosoftOidcClaimsValidator
{
    private const CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

    public function __construct(
        private MicrosoftOidcMetadataProviderInterface $metadata,
        private int $clockSkewSeconds = 60,
    ) {
        if ($this->clockSkewSeconds < 0 || $this->clockSkewSeconds > 300) {
            throw new \InvalidArgumentException('OIDC clock skew is out of bounds.');
        }
    }

    public function validate(
        string $idToken,
        string $expectedAudience,
        string $expectedNonce,
        ?MicrosoftTenantId $expectedTenant = null,
        bool $requireAdmissionRole = true,
    ): MicrosoftOidcClaims {
        try {
            if ($idToken === '' || $expectedAudience === '' || $expectedNonce === '') {
                throw new \UnexpectedValueException('OIDC validation context is incomplete.');
            }

            [$encodedHeader, $encodedPayload] = $this->segments($idToken);
            $header = $this->decodePart($encodedHeader);
            $untrusted = $this->decodePart($encodedPayload);
            if (($header->alg ?? null) !== 'RS256' || !is_string($header->kid ?? null)) {
                throw new \UnexpectedValueException('Unsupported Microsoft token header.');
            }

            $tenantId = new MicrosoftTenantId(is_string($untrusted->tid ?? null) ? $untrusted->tid : '');
            if ($tenantId->value === self::CONSUMER_TENANT) {
                throw new \UnexpectedValueException('Consumer Microsoft accounts are not accepted.');
            }
            if ($expectedTenant !== null && !$expectedTenant->equals($tenantId)) {
                throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::TENANT_MISMATCH);
            }

            $expectedIssuer = 'https://login.microsoftonline.com/' . $tenantId->value . '/v2.0';
            $metadata = $this->metadata->get();
            $keySet = $this->trustedKeySet($metadata, $header->kid, $expectedIssuer);
            if ($keySet === null) {
                $metadata = $this->metadata->get(true);
                $keySet = $this->trustedKeySet($metadata, $header->kid, $expectedIssuer);
            }
            if ($keySet === null) {
                throw new \UnexpectedValueException('No trusted Microsoft signing key matches the token.');
            }

            $previousLeeway = JWT::$leeway;
            JWT::$leeway = $this->clockSkewSeconds;
            try {
                $claims = JWT::decode($idToken, JWK::parseKeySet($keySet, 'RS256'));
            } finally {
                JWT::$leeway = $previousLeeway;
            }

            $this->validateTrustedClaims(
                $claims,
                $tenantId,
                $expectedIssuer,
                $expectedAudience,
                $expectedNonce,
            );

            $objectId = new MicrosoftObjectId((string) $claims->oid);
            $roles = $this->stringList($claims->roles ?? []);
            if (
                $requireAdmissionRole
                && !in_array('Avatawork.User', $roles, true)
                && !in_array('Avatawork.TenantAdmin', $roles, true)
            ) {
                throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::ROLE_MISSING);
            }
            $groups = [];
            if ($requireAdmissionRole) {
                if (
                    ($claims->hasgroups ?? false) === true
                    || isset($claims->_claim_names->groups)
                    || isset($claims->_claim_sources)
                ) {
                    throw new MicrosoftAuthenticationException(MicrosoftAuthenticationException::GROUP_CLAIMS_INCOMPLETE);
                }
                foreach ($this->stringList($claims->groups ?? []) as $groupId) {
                    $groups[] = new MicrosoftObjectId($groupId);
                }
            }

            return new MicrosoftOidcClaims(
                $tenantId,
                $objectId,
                $roles,
                $groups,
                $this->optionalString($claims->name ?? null),
                $this->optionalString($claims->given_name ?? null),
                $this->optionalString($claims->family_name ?? null),
                (new DateTimeImmutable())->setTimestamp((int) $claims->iat),
                $this->optionalString($claims->email ?? null),
                $this->optionalString($claims->preferred_username ?? null),
            );
        } catch (MicrosoftAuthenticationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new MicrosoftAuthenticationException(
                MicrosoftAuthenticationException::TOKEN_INVALID,
                $exception,
            );
        }
    }

    /** @return array{string,string,string} */
    private function segments(string $token): array
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw new \UnexpectedValueException('Malformed Microsoft ID token.');
        }
        return [$segments[0], $segments[1], $segments[2]];
    }

    private function decodePart(string $encoded): object
    {
        $decoded = json_decode(JWT::urlsafeB64Decode($encoded), false, 32, JSON_THROW_ON_ERROR);
        if (!is_object($decoded)) {
            throw new \UnexpectedValueException('Invalid Microsoft ID token JSON.');
        }
        return $decoded;
    }

    /** @return array<string,mixed>|null */
    private function trustedKeySet(
        MicrosoftOidcMetadata $metadata,
        string $kid,
        string $expectedIssuer,
    ): ?array {
        $resolvedMetadataIssuer = str_replace(
            '{tenantid}',
            $this->tenantFromIssuer($expectedIssuer),
            $metadata->issuerTemplate,
        );
        if (!hash_equals($expectedIssuer, $resolvedMetadataIssuer)) {
            return null;
        }

        $keys = [];
        foreach ($metadata->jwks['keys'] ?? [] as $key) {
            if (!is_array($key) || ($key['kid'] ?? null) !== $kid) {
                continue;
            }
            $keyIssuer = $key['issuer'] ?? null;
            if (!is_string($keyIssuer)) {
                continue;
            }
            $resolvedIssuer = str_replace('{tenantid}', $this->tenantFromIssuer($expectedIssuer), $keyIssuer);
            if (!hash_equals($expectedIssuer, $resolvedIssuer)) {
                continue;
            }
            $keys[] = $key;
        }

        return $keys === [] ? null : ['keys' => $keys];
    }

    private function validateTrustedClaims(
        object $claims,
        MicrosoftTenantId $tenantId,
        string $expectedIssuer,
        string $expectedAudience,
        string $expectedNonce,
    ): void {
        if (($claims->ver ?? null) !== '2.0') {
            throw new \UnexpectedValueException('Only Microsoft v2 ID tokens are accepted.');
        }
        if (!is_string($claims->tid ?? null) || !hash_equals($tenantId->value, strtolower($claims->tid))) {
            throw new \UnexpectedValueException('Microsoft tenant claim changed after verification.');
        }
        if (!is_string($claims->iss ?? null) || !hash_equals($expectedIssuer, $claims->iss)) {
            throw new \UnexpectedValueException('Invalid Microsoft token issuer.');
        }
        $audiences = is_array($claims->aud ?? null) ? $claims->aud : [$claims->aud ?? null];
        if (!in_array($expectedAudience, $audiences, true)) {
            throw new \UnexpectedValueException('Invalid Microsoft token audience.');
        }
        if (count($audiences) > 1 && (!is_string($claims->azp ?? null) || !hash_equals($expectedAudience, $claims->azp))) {
            throw new \UnexpectedValueException('Invalid Microsoft authorized party.');
        }
        if (!is_string($claims->nonce ?? null) || !hash_equals($expectedNonce, $claims->nonce)) {
            throw new \UnexpectedValueException('Invalid Microsoft token nonce.');
        }
        if (!isset($claims->exp, $claims->iat) || !is_numeric($claims->exp) || !is_numeric($claims->iat)) {
            throw new \UnexpectedValueException('Microsoft token timestamps are incomplete.');
        }
        $now = time();
        if ((int) $claims->iat > $now + $this->clockSkewSeconds) {
            throw new \UnexpectedValueException('Microsoft token was issued in the future.');
        }
        if (isset($claims->nbf) && (!is_numeric($claims->nbf) || (int) $claims->nbf > $now + $this->clockSkewSeconds)) {
            throw new \UnexpectedValueException('Microsoft token is not valid yet.');
        }
        if (!is_string($claims->oid ?? null)) {
            throw new \UnexpectedValueException('Microsoft object identifier is required.');
        }
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \UnexpectedValueException('Microsoft list claim is invalid.');
        }
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new \UnexpectedValueException('Microsoft list claim item is invalid.');
            }
        }
        return array_values(array_unique($value));
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        return mb_substr(trim($value), 0, 255);
    }

    private function tenantFromIssuer(string $issuer): string
    {
        $parts = explode('/', $issuer);
        return $parts[3] ?? '';
    }
}
