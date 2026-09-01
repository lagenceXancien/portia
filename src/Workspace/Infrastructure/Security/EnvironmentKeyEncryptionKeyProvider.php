<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

use Easy\Container\Attributes\Inject;
use JsonException;
use RuntimeException;
use SensitiveParameter;

/**
 * Local/staging keyring backed by environment configuration.
 *
 * BYOK_KEK_KEYRING is a JSON object whose positive integer keys are versions
 * and whose values are strict base64 encodings of 32 random bytes.
 */
final class EnvironmentKeyEncryptionKeyProvider implements
    KeyEncryptionKeyProviderInterface
{
    /** @var null|array<int,string> */
    private ?array $keys = null;

    public function __construct(
        #[Inject('config.security.byok_kek_keyring')]
        private string $encodedKeyring = '{}',
        #[Inject('config.security.byok_kek_current_version')]
        private int $configuredCurrentVersion = 0,
    ) {
    }

    public function assertReady(): void
    {
        $keys = $this->keys();
        if (
            $this->configuredCurrentVersion < 1
            || !isset($keys[$this->configuredCurrentVersion])
        ) {
            throw new RuntimeException('The BYOK keyring is not ready.');
        }
    }

    public function currentVersion(): int
    {
        $this->assertReady();

        return $this->configuredCurrentVersion;
    }

    public function wrapDek(
        #[SensitiveParameter] string $dek,
        string $aad,
        int $version,
    ): WrappedDek {
        if ($version !== $this->currentVersion() || strlen($dek) !== 32) {
            throw new RuntimeException('The BYOK key wrapping request is invalid.');
        }

        $nonce = random_bytes(24);
        $key = $this->keyForVersion($version);
        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $dek,
                $aad,
                $nonce,
                $key,
            );
        } finally {
            sodium_memzero($key);
        }

        return new WrappedDek($ciphertext, $nonce, $version);
    }

    public function unwrapDek(WrappedDek $wrappedDek, string $aad): string
    {
        $key = $this->keyForVersion($wrappedDek->version);
        try {
            $dek = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $wrappedDek->ciphertext,
                $aad,
                $wrappedDek->nonce,
                $key,
            );
        } finally {
            sodium_memzero($key);
        }

        if (!is_string($dek) || strlen($dek) !== 32) {
            throw new RuntimeException('The BYOK envelope cannot be authenticated.');
        }

        return $dek;
    }

    public function fingerprint(
        #[SensitiveParameter] string $digest,
        string $context,
        int $version,
    ): string {
        $key = $this->keyForVersion($version);
        $fingerprintKey = hash_hmac(
            'sha256',
            'avatawork/byok/fingerprint-key/v1',
            $key,
            true,
        );
        sodium_memzero($key);

        try {
            return hash_hmac(
                'sha256',
                $context . "\0" . $digest,
                $fingerprintKey,
            );
        } finally {
            sodium_memzero($fingerprintKey);
        }
    }

    private function keyForVersion(int $version): string
    {
        $keys = $this->keys();
        if ($version < 1 || !isset($keys[$version])) {
            throw new RuntimeException('The requested BYOK key version is unavailable.');
        }

        return $keys[$version];
    }

    /** @return array<int,string> */
    private function keys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }

        try {
            $configured = json_decode(
                $this->encodedKeyring,
                true,
                16,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'The BYOK keyring configuration is invalid.',
                previous: $exception,
            );
        }

        if (!is_array($configured)) {
            throw new RuntimeException('The BYOK keyring configuration is invalid.');
        }

        $keys = [];
        foreach ($configured as $version => $encoded) {
            if (
                !is_string($encoded)
                || !ctype_digit((string) $version)
                || (int) $version < 1
            ) {
                throw new RuntimeException('The BYOK keyring configuration is invalid.');
            }

            $key = base64_decode($encoded, true);
            if (!is_string($key) || strlen($key) !== 32) {
                throw new RuntimeException('The BYOK keyring configuration is invalid.');
            }

            $keys[(int) $version] = $key;
        }

        $this->keys = $keys;

        return $keys;
    }
}
