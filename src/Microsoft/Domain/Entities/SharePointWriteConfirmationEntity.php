<?php

declare(strict_types=1);

namespace Microsoft\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Microsoft\Domain\ValueObjects\SharePointWriteAction;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_write_confirmation')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_WRITE_CONFIRM_TOKEN', columns: ['token_hash'])]
final class SharePointWriteConfirmationEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: SharePointBindingEntity::class)]
    #[ORM\JoinColumn(name: 'binding_id', nullable: false, onDelete: 'CASCADE')]
    private SharePointBindingEntity $binding;
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'actor_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $actor;
    #[ORM\Column(type: Types::STRING, enumType: SharePointWriteAction::class, length: 24)]
    private SharePointWriteAction $action;
    #[ORM\Column(name: 'payload_hash', type: Types::STRING, length: 64)] private string $payloadHash;
    #[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64)] private string $tokenHash;
    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $expiresAt;
    #[ORM\Column(name: 'consumed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $consumedAt = null;
    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $createdAt;

    public function __construct(
        SharePointBindingEntity $binding,
        UserEntity $actor,
        SharePointWriteAction $action,
        string $payloadHash,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
    ) {
        if (
            preg_match('/^[a-f0-9]{64}$/', $payloadHash) !== 1
            || preg_match('/^[a-f0-9]{64}$/', $tokenHash) !== 1
            || $expiresAt <= new DateTimeImmutable()
        ) {
            throw new DomainException('Invalid SharePoint write confirmation.');
        }
        $this->id = new Id();
        $this->workspace = $binding->getWorkspace();
        $this->binding = $binding;
        $this->actor = $actor;
        $this->action = $action;
        $this->payloadHash = $payloadHash;
        $this->tokenHash = $tokenHash;
        $this->expiresAt = $expiresAt;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }
    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }
    public function getBinding(): SharePointBindingEntity
    {
        return $this->binding;
    }
    public function getActor(): UserEntity
    {
        return $this->actor;
    }
    public function getAction(): SharePointWriteAction
    {
        return $this->action;
    }
    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function consume(UserEntity $actor, SharePointWriteAction $action, string $payloadHash): void
    {
        if (
            $this->consumedAt !== null
            || $this->expiresAt <= new DateTimeImmutable()
            || !$this->actor->getId()->equals($actor->getId())
            || $this->action !== $action
            || !hash_equals($this->payloadHash, $payloadHash)
        ) {
            throw new DomainException('SharePoint write confirmation is invalid or expired.');
        }
        $this->consumedAt = new DateTimeImmutable();
    }
}
