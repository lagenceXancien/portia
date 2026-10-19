<?php

declare(strict_types=1);

namespace Rag\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use DomainException;
use Rag\Domain\ValueObjects\SharePointAccessDecision;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'sharepoint_document_user_access')]
#[ORM\UniqueConstraint(name: 'UNIQ_SP_USER_DOCUMENT_ACCESS', columns: ['workspace_id', 'document_id', 'user_id'])]
final class SharePointDocumentUserAccessEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)] private Id $id;
    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;
    #[ORM\ManyToOne(targetEntity: RagRemoteDocumentEntity::class)]
    #[ORM\JoinColumn(name: 'document_id', nullable: false, onDelete: 'CASCADE')]
    private RagRemoteDocumentEntity $document;
    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;
    #[ORM\Column(type: Types::STRING, enumType: SharePointAccessDecision::class, length: 8)]
    private SharePointAccessDecision $decision;
    #[ORM\Column(name: 'source_version', type: Types::INTEGER)] private int $sourceVersion;
    #[ORM\Column(name: 'reason_code', type: Types::STRING, length: 64)] private string $reasonCode;
    #[ORM\Column(name: 'checked_at', type: Types::DATETIME_IMMUTABLE)] private DateTimeImmutable $checkedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        RagRemoteDocumentEntity $document,
        UserEntity $user,
        SharePointAccessDecision $decision,
        string $reasonCode,
    ) {
        if (
            !$document->getWorkspace()->getId()->equals($workspace->getId())
            || (
                !$workspace->getOwner()->getId()->equals($user->getId())
                && !$workspace->hasUser($user)
            )
        ) {
            throw new DomainException('SharePoint access decision scope is inconsistent.');
        }
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->document = $document;
        $this->user = $user;
        $this->record($decision, $document->getVersion(), $reasonCode);
    }

    public function record(SharePointAccessDecision $decision, int $sourceVersion, string $reasonCode): void
    {
        if ($sourceVersion < 1 || preg_match('/^[A-Z0-9_]{3,64}$/', $reasonCode) !== 1) {
            throw new DomainException('Invalid SharePoint access decision.');
        }
        $this->decision = $decision;
        $this->sourceVersion = $sourceVersion;
        $this->reasonCode = $reasonCode;
        $this->checkedAt = new DateTimeImmutable();
    }

    public function getDecision(): SharePointAccessDecision { return $this->decision; }
    public function getId(): Id { return $this->id; }
    public function getWorkspace(): WorkspaceEntity { return $this->workspace; }
    public function getDocument(): RagRemoteDocumentEntity { return $this->document; }
    public function getUser(): UserEntity { return $this->user; }
    public function getSourceVersion(): int { return $this->sourceVersion; }
    public function getReasonCode(): string { return $this->reasonCode; }
    public function getCheckedAt(): DateTimeImmutable { return $this->checkedAt; }
}
