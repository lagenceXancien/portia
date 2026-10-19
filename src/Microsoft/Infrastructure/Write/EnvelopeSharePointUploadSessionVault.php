<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Write;

use DateTimeImmutable;
use DomainException;
use Microsoft\Application\Security\MasterKeyProviderInterface;
use Microsoft\Application\Security\SensitiveTokenLease;
use Microsoft\Application\Write\SharePointUploadSessionVaultInterface;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Shared\Domain\ValueObjects\Id;
use Throwable;

final class EnvelopeSharePointUploadSessionVault implements SharePointUploadSessionVaultInterface
{
    public function __construct(private MasterKeyProviderInterface $masterKeys)
    {
    }

    public function store(
        SharePointWriteOperationEntity $operation,
        string $uploadUrl,
        DateTimeImmutable $expiresAt,
    ): void {
        if ($uploadUrl === '' || $expiresAt <= new DateTimeImmutable()) {
            throw new DomainException('The SharePoint upload session is invalid.');
        }
        $dataKey = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $keyNonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $keyVersion = $this->masterKeys->currentVersion();
        $masterKey = $this->masterKeys->keyForVersion($keyVersion);
        $aad = $this->aad($operation);
        try {
            $operation->storeUploadSession([
                'ciphertext' => base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                    $uploadUrl,
                    $aad,
                    $nonce,
                    $dataKey,
                )),
                'nonce' => base64_encode($nonce),
                'wrapped_key' => base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                    $dataKey,
                    $aad . '|dek',
                    $keyNonce,
                    $masterKey,
                )),
                'key_nonce' => base64_encode($keyNonce),
                'key_version' => $keyVersion,
            ], $expiresAt);
        } finally {
            sodium_memzero($dataKey);
            sodium_memzero($masterKey);
        }
    }

    public function retrieveForUse(
        Id $workspaceId,
        SharePointWriteOperationEntity $operation,
    ): SensitiveTokenLease {
        $this->assertWorkspace($workspaceId, $operation);
        $payload = $operation->encryptedUploadSession();
        if ($payload === null || $payload['expires_at'] <= new DateTimeImmutable()) {
            throw new DomainException('The SharePoint upload session is unavailable or expired.');
        }
        $masterKey = $this->masterKeys->keyForVersion($payload['key_version']);
        $aad = $this->aad($operation);
        try {
            $dataKey = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $this->decode($payload['wrapped_key']),
                $aad . '|dek',
                $this->decode($payload['key_nonce']),
                $masterKey,
            );
            if ($dataKey === false) {
                throw new DomainException('Upload session integrity validation failed.');
            }
            $uploadUrl = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $this->decode($payload['ciphertext']),
                $aad,
                $this->decode($payload['nonce']),
                $dataKey,
            );
            if ($uploadUrl === false) {
                throw new DomainException('Upload session integrity validation failed.');
            }
            return new SensitiveTokenLease($uploadUrl);
        } catch (Throwable $error) {
            if ($error instanceof DomainException) {
                throw $error;
            }
            throw new DomainException('Upload session integrity validation failed.', 0, $error);
        } finally {
            sodium_memzero($masterKey);
            if (isset($dataKey) && is_string($dataKey)) {
                sodium_memzero($dataKey);
            }
        }
    }

    public function destroy(Id $workspaceId, SharePointWriteOperationEntity $operation): void
    {
        $this->assertWorkspace($workspaceId, $operation);
        $operation->destroyUploadSession();
    }

    private function aad(SharePointWriteOperationEntity $operation): string
    {
        return implode('|', [
            'avatawork-ms-upload-session',
            '1',
            (string) $operation->getWorkspace()->getId(),
            $operation->getBinding()->getSite()->getConnection()->getTenantId()->value,
            (string) $operation->getId(),
        ]);
    }

    private function assertWorkspace(Id $workspaceId, SharePointWriteOperationEntity $operation): void
    {
        if (!$operation->getWorkspace()->getId()->equals($workspaceId)) {
            throw new DomainException('The SharePoint upload session is unavailable.');
        }
    }

    private function decode(string $encoded): string
    {
        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            throw new DomainException('Encrypted upload session material is invalid.');
        }
        return $decoded;
    }
}
