<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Security;

use Microsoft\Application\Security\MasterKeyProviderInterface;
use RuntimeException;

final class EnvironmentMasterKeyProvider implements MasterKeyProviderInterface
{
    /** @var array<string, string>|null */
    private ?array $keys = null;

    public function currentVersion(): string
    {
        $version = trim((string) (env('MICROSOFT_TOKEN_MASTER_KEY_VERSION', '')));
        if ($version === '') {
            throw new RuntimeException('The Microsoft token master key version is not configured.');
        }

        return $version;
    }

    public function keyForVersion(string $version): string
    {
        $keys = $this->loadKeys();
        if (!isset($keys[$version])) {
            throw new RuntimeException('The requested Microsoft token master key version is unavailable.');
        }
        $decoded = base64_decode($keys[$version], true);
        if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new RuntimeException('A Microsoft token master key has an invalid encoding or length.');
        }

        return $decoded;
    }

    /** @return array<string, string> */
    private function loadKeys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }
        $path = trim((string) (env('MICROSOFT_TOKEN_MASTER_KEYRING_FILE', '')));
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('The Microsoft token master keyring file is unavailable.');
        }
        $decoded = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('The Microsoft token master keyring is invalid.');
        }
        foreach ($decoded as $version => $key) {
            if (!is_string($version) || !is_string($key) || $version === '' || $key === '') {
                throw new RuntimeException('The Microsoft token master keyring contains an invalid entry.');
            }
        }

        /** @var array<string, string> $decoded */
        return $this->keys = $decoded;
    }
}
