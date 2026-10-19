<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Infrastructure\Security\CertificateKeyringLoader;
use RuntimeException;

final class EnvironmentGraphClientAssertionProvider implements GraphClientAssertionProviderInterface
{
    public function __construct(
        private ?CertificateKeyringLoader $keyrings = null,
    ) {
        $this->keyrings ??= new CertificateKeyringLoader();
    }

    public function assertionFor(
        GraphAccessMode $mode,
        MicrosoftTenantId $tenantId,
        MicrosoftClientId $clientId,
        string $audience,
    ): string {
        $this->assertAudience($tenantId, $audience);
        $prefix = $mode === GraphAccessMode::DELEGATED
            ? 'MICROSOFT_GRAPH_DELEGATED'
            : 'MICROSOFT_GRAPH_SERVICE';
        $assertion = trim((string) env($prefix . '_CLIENT_ASSERTION', ''));
        if ($assertion !== '') {
            return $assertion;
        }

        $keyring = $this->keyrings?->load($prefix) ?? [];
        $version = trim((string) env($prefix . '_CERTIFICATE_CURRENT_VERSION', ''));
        $entry = is_array($keyring) && $version !== '' ? ($keyring[$version] ?? null) : null;
        if (!is_array($entry)) {
            throw new RuntimeException('A workload identity or certificate-backed Graph assertion is required.');
        }
        $privateKey = base64_decode($entry['private_key_b64'], true);
        $certificate = base64_decode($entry['certificate_b64'], true);
        if (!is_string($privateKey) || !is_string($certificate)) {
            throw new RuntimeException('The Microsoft Graph certificate material is invalid.');
        }
        $certificateDer = preg_replace(
            '/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/',
            '',
            $certificate,
        );
        $certificateDer = is_string($certificateDer) ? base64_decode($certificateDer, true) : false;
        if (!is_string($certificateDer) || $certificateDer === '') {
            throw new RuntimeException('The Microsoft Graph certificate is invalid.');
        }

        $header = $this->base64Url(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
            'x5t#S256' => $this->base64Url(hash('sha256', $certificateDer, true)),
            'kid' => $version,
        ], JSON_THROW_ON_ERROR));
        $now = time();
        $payload = $this->base64Url(json_encode([
            'aud' => $audience,
            'iss' => $clientId->value,
            'sub' => $clientId->value,
            'jti' => bin2hex(random_bytes(16)),
            'nbf' => $now - 30,
            'iat' => $now,
            'exp' => $now + 300,
        ], JSON_THROW_ON_ERROR));
        $input = $header . '.' . $payload;
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false || !openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Unable to sign the Microsoft Graph assertion.');
        }

        return $input . '.' . $this->base64Url($signature);
    }

    private function assertAudience(MicrosoftTenantId $tenantId, string $audience): void
    {
        if ($audience !== 'https://login.microsoftonline.com/' . $tenantId->value . '/oauth2/v2.0/token') {
            throw new RuntimeException('The Microsoft Graph token endpoint is not trusted.');
        }
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
