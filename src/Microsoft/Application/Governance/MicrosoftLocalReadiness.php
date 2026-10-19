<?php

declare(strict_types=1);

namespace Microsoft\Application\Governance;

use Microsoft\Application\Security\MicrosoftApplicationRegistrationPolicy;
use Microsoft\Infrastructure\Security\CertificateKeyringLoader;
use Microsoft\Infrastructure\Security\MicrosoftKeyMaterial;
use Throwable;

final class MicrosoftLocalReadiness
{
    public function __construct(
        private ?CertificateKeyringLoader $keyrings = null,
        private ?MicrosoftApplicationRegistrationPolicy $registrations = null,
    ) {
        $this->keyrings ??= new CertificateKeyringLoader();
        $this->registrations ??= new MicrosoftApplicationRegistrationPolicy();
    }

    /** @return array{ready:bool,checks:list<array{key:string,label:string,ready:bool,detail:string}>} */
    public function inspect(
        ?string $ssoClientId,
        ?string $delegatedClientId,
        ?string $serviceClientId,
        ?string $delegatedRedirectUri,
    ): array {
        $checks = [];
        $this->check($checks, 'applications', 'Three separate apps', function () use (
            $ssoClientId,
            $delegatedClientId,
            $serviceClientId,
        ): void {
            $this->registrations?->validate(
                trim((string) $ssoClientId),
                trim((string) $delegatedClientId),
                trim((string) $serviceClientId),
            );
        }, 'Enter the three Entra application IDs.');
        $this->check($checks, 'redirect', 'Exact SharePoint callback', function () use ($delegatedRedirectUri): void {
            $uri = parse_url(trim((string) $delegatedRedirectUri));
            if (
                $uri === false
                || !isset($uri['scheme'], $uri['host'])
                || strtolower((string) $uri['scheme']) !== 'https'
                || ($uri['path'] ?? '') !== '/microsoft/graph/callback'
                || isset($uri['user'], $uri['pass'], $uri['query'], $uri['fragment'])
            ) {
                throw new \RuntimeException('Invalid callback.');
            }
        }, 'Microsoft requires HTTPS for this host: serve the site over HTTPS, then reload this page.');
        $development = in_array(strtolower(trim((string) env('ENVIRONMENT', 'production'))), ['dev', 'development', 'local'], true);
        foreach (
            [
                'sso_certificate' => ['SSO certificate', 'MICROSOFT_SSO'],
                'delegated_certificate' => ['Delegated certificate', 'MICROSOFT_GRAPH_DELEGATED'],
                'service_certificate' => ['Service certificate', 'MICROSOFT_GRAPH_SERVICE'],
            ] as $key => [$label, $prefix]
        ) {
            $this->check($checks, $key, $label, function () use ($prefix): string {
                $version = trim((string) env($prefix . '_CERTIFICATE_CURRENT_VERSION', ''));
                $keyring = $this->keyrings?->load($prefix) ?? [];
                if ($version === '' || !isset($keyring[$version])) {
                    throw new \RuntimeException('Missing certificate.');
                }
                // Nothing read the expiry: every Microsoft function would have
                // stopped the same day, without warning.
                $expires = MicrosoftKeyMaterial::expiresAt($keyring[$version]['certificate_b64']);
                if ($expires === null || $expires < new \DateTimeImmutable('+30 days')) {
                    throw new \RuntimeException('Certificate expired or expiring.');
                }

                return sprintf(__('Valid until %s'), $expires->format('d/m/Y'));
            }, $development
                ? 'Run the local Microsoft setup again.'
                : 'Missing, expired or expiring within 30 days: run php bin/console app:microsoft:certificates --rotate, upload the new public certificates to Entra, then activate them.');
        }
        $this->check($checks, 'token_vault', 'Token encryption key', function (): void {
            $path = trim((string) env('MICROSOFT_TOKEN_MASTER_KEYRING_FILE', ''));
            $version = trim((string) env('MICROSOFT_TOKEN_MASTER_KEY_VERSION', ''));
            if ($path === '' || $version === '' || !is_file($path) || !is_readable($path)) {
                throw new \RuntimeException('Missing token vault.');
            }
            $keyring = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
            $decoded = is_array($keyring) && is_string($keyring[$version] ?? null)
                ? base64_decode($keyring[$version], true)
                : false;
            if (!is_string($decoded) || strlen($decoded) !== 32) {
                throw new \RuntimeException('Invalid token vault.');
            }
        }, $development
            ? 'Run the local Microsoft setup again.'
            : 'Run php bin/console app:microsoft:certificates: it creates the missing key.');

        return [
            'ready' => !in_array(false, array_column($checks, 'ready'), true),
            'checks' => $checks,
        ];
    }

    /** @param list<array{key:string,label:string,ready:bool,detail:string}> $checks */
    private function check(
        array &$checks,
        string $key,
        string $label,
        callable $probe,
        string $failure,
    ): void {
        // Only the admin settings page calls this, inside a web request.
        $label = __($label);
        try {
            $detail = $probe();
            $checks[] = ['key' => $key, 'label' => $label, 'ready' => true, 'detail' => is_string($detail) ? $detail : __('Ready')];
        } catch (Throwable) {
            $checks[] = ['key' => $key, 'label' => $label, 'ready' => false, 'detail' => __($failure)];
        }
    }
}
