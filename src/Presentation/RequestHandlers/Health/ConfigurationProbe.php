<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Health;

use Easy\Container\Attributes\Inject;

/**
 * Whether the secrets the application cannot work without are present:
 * the session signing key and the audit and BYOK keyrings. Only a boolean is
 * exposed; values, versions and key material are never reported.
 */
final class ConfigurationProbe
{
    public function __construct(
        #[Inject('config.security.byok_kek_current_version')]
        private int $byokKeyVersion = 0,
        #[Inject('config.security.byok_kek_keyring')]
        private string $byokKeyring = '{}',
    ) {
    }

    public function isConfigured(): bool
    {
        return trim((string) env('JWT_TOKEN', '')) !== ''
            && (int) env('AUDIT_LOG_HMAC_CURRENT_VERSION', 0) >= 1
            && trim((string) env('AUDIT_LOG_HMAC_KEYS', '{}')) !== '{}'
            && $this->byokKeyVersion >= 1
            && trim($this->byokKeyring) !== '{}';
    }
}
