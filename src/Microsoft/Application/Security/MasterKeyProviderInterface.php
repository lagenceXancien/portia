<?php

declare(strict_types=1);

namespace Microsoft\Application\Security;

interface MasterKeyProviderInterface
{
    public function currentVersion(): string;

    /** Returns exactly SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES raw bytes. */
    public function keyForVersion(string $version): string;
}
