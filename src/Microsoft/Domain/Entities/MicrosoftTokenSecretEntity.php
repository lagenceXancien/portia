<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'microsoft_token_secret')]
#[ORM\UniqueConstraint(name: 'UNIQ_MS_TOKEN_CREDENTIAL', columns: ['credential_id'])]
final class MicrosoftTokenSecretEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\OneToOne(targetEntity: DelegatedCredentialEntity::class)]
    #[ORM\JoinColumn(name: 'credential_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private DelegatedCredentialEntity $credential;

    #[ORM\Column(name: 'token_ciphertext', type: Types::TEXT)]
    private string $tokenCiphertext;

    #[ORM\Column(name: 'token_nonce', type: Types::STRING, length: 64)]
    private string $tokenNonce;

    #[ORM\Column(name: 'wrapped_data_key', type: Types::STRING, length: 255)]
    private string $wrappedDataKey;

    #[ORM\Column(name: 'key_nonce', type: Types::STRING, length: 64)]
    private string $keyNonce;

    #[ORM\Column(name: 'master_key_version', type: Types::STRING, length: 64)]
    private string $masterKeyVersion;

    #[ORM\Column(name: 'aad_version', type: Types::INTEGER)]
    private int $aadVersion = 1;

    #[ORM\Column(name: 'secret_version', type: Types::INTEGER)]
    private int $secretVersion = 1;

    #[ORM\Column(name: 'destroyed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $destroyedAt = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        DelegatedCredentialEntity $credential,
        string $tokenCiphertext,
        string $tokenNonce,
        string $wrappedDataKey,
        string $keyNonce,
        string $masterKeyVersion,
    ) {
        $this->id = new Id();
        $this->workspace = $credential->getWorkspace();
        $this->credential = $credential;
        $this->replace(
            $tokenCiphertext,
            $tokenNonce,
            $wrappedDataKey,
            $keyNonce,
            $masterKeyVersion,
        );
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getCredential(): DelegatedCredentialEntity
    {
        return $this->credential;
    }

    /** @return array{ciphertext:string,nonce:string,wrapped_key:string,key_nonce:string,key_version:string,aad_version:int,secret_version:int} */
    public function encryptedPayload(): array
    {
        if ($this->destroyedAt !== null) {
            throw new DomainException('The token secret was destroyed.');
        }

        return [
            'ciphertext' => $this->tokenCiphertext,
            'nonce' => $this->tokenNonce,
            'wrapped_key' => $this->wrappedDataKey,
            'key_nonce' => $this->keyNonce,
            'key_version' => $this->masterKeyVersion,
            'aad_version' => $this->aadVersion,
            'secret_version' => $this->secretVersion,
        ];
    }

    public function replace(
        string $tokenCiphertext,
        string $tokenNonce,
        string $wrappedDataKey,
        string $keyNonce,
        string $masterKeyVersion,
    ): void {
        foreach ([$tokenCiphertext, $tokenNonce, $wrappedDataKey, $keyNonce, $masterKeyVersion] as $value) {
            if ($value === '') {
                throw new DomainException('Encrypted token material cannot be empty.');
            }
        }
        $this->tokenCiphertext = $tokenCiphertext;
        $this->tokenNonce = $tokenNonce;
        $this->wrappedDataKey = $wrappedDataKey;
        $this->keyNonce = $keyNonce;
        $this->masterKeyVersion = $masterKeyVersion;
        $this->secretVersion = isset($this->updatedAt) ? $this->secretVersion + 1 : 1;
        $this->destroyedAt = null;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function destroy(): void
    {
        if ($this->destroyedAt !== null) {
            return;
        }
        $this->tokenCiphertext = '[destroyed]';
        $this->tokenNonce = '[destroyed]';
        $this->wrappedDataKey = '[destroyed]';
        $this->keyNonce = '[destroyed]';
        $this->masterKeyVersion = '[destroyed]';
        $this->destroyedAt = new DateTimeImmutable();
        $this->updatedAt = $this->destroyedAt;
        $this->secretVersion++;
    }

    /** @return array{token_material:string,credential_id:string} */
    public function __debugInfo(): array
    {
        return [
            'token_material' => '[redacted]',
            'credential_id' => (string) $this->credential->getId(),
        ];
    }
}
