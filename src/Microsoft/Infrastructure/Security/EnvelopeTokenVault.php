<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Security;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Application\Security\MasterKeyProviderInterface;
use Microsoft\Application\Security\SensitiveTokenLease;
use Microsoft\Application\Security\TokenVaultInterface;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTokenSecretEntity;
use Microsoft\Domain\Repositories\MicrosoftTokenSecretRepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;

final class EnvelopeTokenVault implements TokenVaultInterface
{
    public function __construct(
        private MicrosoftTokenSecretRepositoryInterface $secrets,
        private MasterKeyProviderInterface $masterKeys,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function store(DelegatedCredentialEntity $credential, string $refreshToken): void
    {
        $this->assertToken($refreshToken);
        if (!$credential->isUsable()) {
            throw new DomainException('The delegated credential is not usable.');
        }
        $workspaceId = $credential->getWorkspace()->getId();
        if ($this->secrets->findForWorkspaceCredential($workspaceId, $credential) !== null) {
            throw new DomainException('A token secret already exists for this credential.');
        }
        $payload = $this->encrypt($credential, $refreshToken);
        $secret = new MicrosoftTokenSecretEntity($credential, ...array_values($payload));
        $this->secrets->add($secret);
    }

    public function retrieveForUse(Id $workspaceId, DelegatedCredentialEntity $credential): SensitiveTokenLease
    {
        $this->assertWorkspace($workspaceId, $credential);
        // Another process (the access warm-up cron, a parallel chat request)
        // may have rotated this token since this process loaded it: the secret
        // is bound to the credential version, so a stale copy never decrypts.
        $this->entityManager->refresh($credential);
        if (!$credential->isUsable()) {
            throw new DomainException('The delegated credential is not usable.');
        }
        $secret = $this->requiredSecret($workspaceId, $credential);
        $this->entityManager->refresh($secret);

        return new SensitiveTokenLease($this->decrypt($credential, $secret));
    }

    public function rotate(
        Id $workspaceId,
        DelegatedCredentialEntity $credential,
        string $newRefreshToken,
        ?DateTimeImmutable $expiresAt = null,
    ): void {
        $this->assertWorkspace($workspaceId, $credential);
        $this->assertToken($newRefreshToken);
        $secret = $this->requiredSecret($workspaceId, $credential);

        $this->entityManager->wrapInTransaction(function () use (
            $credential,
            $expiresAt,
            $newRefreshToken,
            $secret,
        ): void {
            $credential->recordRotation($expiresAt);
            $payload = $this->encrypt($credential, $newRefreshToken);
            $secret->replace(...array_values($payload));
            $this->entityManager->flush();
        });
    }

    public function revoke(Id $workspaceId, DelegatedCredentialEntity $credential): void
    {
        $this->assertWorkspace($workspaceId, $credential);
        $secret = $this->secrets->findForWorkspaceCredential($workspaceId, $credential);
        $this->entityManager->wrapInTransaction(function () use ($credential, $secret): void {
            $credential->revoke();
            $this->entityManager->flush();
            $secret?->destroy();
            $this->entityManager->flush();
        });
    }

    public function destroy(Id $workspaceId, DelegatedCredentialEntity $credential): void
    {
        $this->assertWorkspace($workspaceId, $credential);
        $secret = $this->secrets->findForWorkspaceCredential($workspaceId, $credential);
        if ($secret !== null) {
            $secret->destroy();
        }
    }

    /** @return array{ciphertext:string,nonce:string,wrapped_key:string,key_nonce:string,key_version:string} */
    private function encrypt(DelegatedCredentialEntity $credential, string $token): array
    {
        $dataKey = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $keyNonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $keyVersion = $this->masterKeys->currentVersion();
        $masterKey = $this->masterKeys->keyForVersion($keyVersion);
        $aad = $this->aad($credential);
        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($token, $aad, $nonce, $dataKey);
            $wrappedKey = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $dataKey,
                $aad . '|dek',
                $keyNonce,
                $masterKey,
            );
        } finally {
            sodium_memzero($dataKey);
            sodium_memzero($masterKey);
        }

        return [
            'ciphertext' => base64_encode($ciphertext),
            'nonce' => base64_encode($nonce),
            'wrapped_key' => base64_encode($wrappedKey),
            'key_nonce' => base64_encode($keyNonce),
            'key_version' => $keyVersion,
        ];
    }

    private function decrypt(DelegatedCredentialEntity $credential, MicrosoftTokenSecretEntity $secret): string
    {
        $payload = $secret->encryptedPayload();
        $masterKey = $this->masterKeys->keyForVersion($payload['key_version']);
        $aad = $this->aad($credential, $payload['aad_version']);
        try {
            $dataKey = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $this->decode($payload['wrapped_key']),
                $aad . '|dek',
                $this->decode($payload['key_nonce']),
                $masterKey,
            );
            if ($dataKey === false) {
                throw new DomainException('Encrypted token integrity validation failed.');
            }
            $token = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $this->decode($payload['ciphertext']),
                $aad,
                $this->decode($payload['nonce']),
                $dataKey,
            );
            if ($token === false) {
                throw new DomainException('Encrypted token integrity validation failed.');
            }

            return $token;
        } catch (Throwable $error) {
            if ($error instanceof DomainException) {
                throw $error;
            }
            throw new DomainException('Encrypted token integrity validation failed.', 0, $error);
        } finally {
            sodium_memzero($masterKey);
            if (isset($dataKey) && is_string($dataKey)) {
                sodium_memzero($dataKey);
            }
        }
    }

    private function aad(DelegatedCredentialEntity $credential, int $aadVersion = 1): string
    {
        return implode('|', [
            'avatawork-ms-token',
            (string) $aadVersion,
            (string) $credential->getWorkspace()->getId(),
            $credential->getConnection()->getTenantId()->value,
            $credential->getIdentity()->getObjectId()->value,
            $credential->getClientId()->value,
            (string) $credential->getCredentialVersion(),
        ]);
    }

    private function requiredSecret(
        Id $workspaceId,
        DelegatedCredentialEntity $credential,
    ): MicrosoftTokenSecretEntity {
        $secret = $this->secrets->findForWorkspaceCredential($workspaceId, $credential);
        if ($secret === null) {
            throw new DomainException('No token secret is available for this credential.');
        }

        return $secret;
    }

    private function assertWorkspace(Id $workspaceId, DelegatedCredentialEntity $credential): void
    {
        if (!$credential->getWorkspace()->getId()->equals($workspaceId)) {
            throw new DomainException('Delegated credential is unavailable.');
        }
    }

    private function assertToken(string $token): void
    {
        if ($token === '' || strlen($token) > 16384 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $token) === 1) {
            throw new DomainException('Invalid refresh token material.');
        }
    }

    private function decode(string $encoded): string
    {
        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            throw new DomainException('Encrypted token material is invalid.');
        }

        return $decoded;
    }
}
