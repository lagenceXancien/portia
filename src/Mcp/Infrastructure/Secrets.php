<?php

declare(strict_types=1);

namespace Mcp\Infrastructure;

use SensitiveParameter;
use Shared\Domain\ValueObjects\Ciphertext;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;

/**
 * Moves secrets in and out of the encrypted columns, bound to the row and
 * field they belong to (each entity's encryptionContext()).
 */
final class Secrets
{
    public function __construct(
        private readonly EncrypterInterface $encrypter,
    ) {
    }

    /**
     * @throws CryptoException No key is configured, or encryption failed.
     *  Never falls back to storing the plaintext.
     */
    public function seal(#[SensitiveParameter] ?string $plaintext, string $context): Ciphertext
    {
        if ($plaintext === null || $plaintext === '') {
            return new Ciphertext();
        }

        return new Ciphertext($this->encrypter->encrypt($plaintext, $context));
    }

    /**
     * @return string|null Null for an empty column.
     * @throws CryptoException The key is missing or changed, or the value
     *  was moved from another row.
     */
    public function open(Ciphertext $ciphertext, string $context): ?string
    {
        if ($ciphertext->isEmpty()) {
            return null;
        }

        return $this->encrypter->decrypt((string) $ciphertext->value, $context);
    }
}
