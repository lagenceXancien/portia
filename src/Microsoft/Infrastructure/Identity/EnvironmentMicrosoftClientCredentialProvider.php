<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Identity;

use Microsoft\Application\Security\MicrosoftClientCredentialProviderInterface;
use Microsoft\Infrastructure\Security\CertificateKeyringLoader;
use RuntimeException;

final class EnvironmentMicrosoftClientCredentialProvider implements MicrosoftClientCredentialProviderInterface
{
    public function __construct(
        private ?CertificateKeyringLoader $keyrings = null,
    ) {
        $this->keyrings ??= new CertificateKeyringLoader();
    }

    public function parameters(string $clientId, string $tokenEndpoint): array
    {
        $assertion = trim((string) env('MICROSOFT_SSO_CLIENT_ASSERTION'));
        if ($assertion === '') {
            $assertion = $this->certificateAssertion($clientId, $tokenEndpoint);
        }

        return [
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $assertion,
        ];
    }

    private function certificateAssertion(
        string $clientId,
        string $tokenEndpoint,
    ): string {
        $this->assertMicrosoftTokenEndpoint($tokenEndpoint);
        $keyring = $this->keyrings?->load('MICROSOFT_SSO') ?? [];
        $version = (string) env('MICROSOFT_SSO_CERTIFICATE_CURRENT_VERSION', '');
        $entry = is_array($keyring) && $version !== ''
            ? ($keyring[$version] ?? null)
            : null;
        if (!is_array($entry)) {
            throw new RuntimeException(
                'A workload identity or certificate-backed Microsoft assertion is required.',
            );
        }
        $privateKey = base64_decode($entry['private_key_b64'], true);
        $certificate = base64_decode($entry['certificate_b64'], true);
        if (!is_string($privateKey) || !is_string($certificate)) {
            throw new RuntimeException('The Microsoft SSO certificate material is invalid.');
        }

        $certificateDer = $this->certificateDer($certificate);
        $header = $this->base64Url(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
            'x5t#S256' => $this->base64Url(hash('sha256', $certificateDer, true)),
            'kid' => $version,
        ], JSON_THROW_ON_ERROR));
        $now = time();
        $payload = $this->base64Url(json_encode([
            'aud' => $tokenEndpoint,
            'iss' => $clientId,
            'sub' => $clientId,
            'jti' => bin2hex(random_bytes(16)),
            'nbf' => $now - 30,
            'iat' => $now,
            'exp' => $now + 300,
        ], JSON_THROW_ON_ERROR));
        $input = $header . '.' . $payload;
        $key = openssl_pkey_get_private($privateKey);
        if (
            $key === false
            || !openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)
        ) {
            throw new RuntimeException('Unable to sign the Microsoft SSO assertion.');
        }

        return $input . '.' . $this->base64Url($signature);
    }

    private function assertMicrosoftTokenEndpoint(string $tokenEndpoint): void
    {
        $parts = parse_url($tokenEndpoint);
        if (
            $parts === false
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? ''))
                !== 'login.microsoftonline.com'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || preg_match(
                '#\A/(?:organizations|[0-9a-f-]{36})/oauth2/v2\.0/token\z#D',
                strtolower((string) ($parts['path'] ?? '')),
            ) !== 1
        ) {
            throw new RuntimeException('The Microsoft token endpoint is not trusted.');
        }
    }

    private function certificateDer(string $certificate): string
    {
        $der = preg_replace(
            '/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/',
            '',
            $certificate,
        );
        $decoded = is_string($der) ? base64_decode($der, true) : false;
        if (!is_string($decoded) || $decoded === '') {
            throw new RuntimeException('The Microsoft SSO certificate is invalid.');
        }
        return $decoded;
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
