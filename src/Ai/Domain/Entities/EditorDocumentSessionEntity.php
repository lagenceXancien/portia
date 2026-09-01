<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'editor_document_session')]
#[ORM\UniqueConstraint(name: 'UNIQ_EDITOR_SESSION_DOCUMENT_USER_TAB', columns: ['document_id', 'user_id', 'tab_id'])]
#[ORM\Index(columns: ['document_id', 'last_seen_at'], name: 'IDX_EDITOR_SESSION_DOCUMENT_SEEN')]
#[ORM\Index(columns: ['workspace_id'], name: 'IDX_EDITOR_SESSION_WORKSPACE')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_EDITOR_SESSION_USER')]
class EditorDocumentSessionEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: DocumentEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private DocumentEntity $document;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, length: 80, name: 'tab_id')]
    private string $tabId;

    #[ORM\Column(type: Types::STRING, length: 24, name: 'mode', options: ['default' => 'viewing'])]
    private string $mode = 'viewing';

    #[ORM\Column(type: Types::STRING, length: 120, name: 'focused_block_id', nullable: true)]
    private ?string $focusedBlockId = null;

    #[ORM\Column(type: Types::STRING, length: 240, name: 'selection_excerpt', nullable: true)]
    private ?string $selectionExcerpt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'last_seen_at')]
    private DateTimeInterface $lastSeenAt;

    public function __construct(
        DocumentEntity $document,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $tabId
    ) {
        $this->id = new Id();
        $this->document = $document;
        $this->workspace = $workspace;
        $this->user = $user;
        $this->tabId = trim($tabId);
        $this->createdAt = new DateTimeImmutable();
        $this->lastSeenAt = $this->createdAt;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getDocument(): DocumentEntity
    {
        return $this->document;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getTabId(): string
    {
        return $this->tabId;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getFocusedBlockId(): ?string
    {
        return $this->focusedBlockId;
    }

    public function getSelectionExcerpt(): ?string
    {
        return $this->selectionExcerpt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): DateTimeInterface
    {
        return $this->lastSeenAt;
    }

    public function touch(
        string $mode = 'viewing',
        ?string $focusedBlockId = null,
        ?string $selectionExcerpt = null
    ): self {
        $this->mode = in_array($mode, ['viewing', 'editing'], true) ? $mode : 'viewing';
        $this->focusedBlockId = $focusedBlockId ? mb_substr($focusedBlockId, 0, 120) : null;
        $this->selectionExcerpt = $selectionExcerpt ? mb_substr($selectionExcerpt, 0, 240) : null;
        $this->lastSeenAt = new DateTimeImmutable();

        return $this;
    }
}
