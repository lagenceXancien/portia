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
#[ORM\Table(name: 'editor_document_revision')]
#[ORM\Index(columns: ['document_id', 'created_at'], name: 'IDX_EDITOR_REVISION_DOCUMENT_CREATED')]
#[ORM\Index(columns: ['workspace_id'], name: 'IDX_EDITOR_REVISION_WORKSPACE')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_EDITOR_REVISION_USER')]
class EditorDocumentRevisionEntity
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

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title', nullable: true)]
    private ?string $title = null;

    #[ORM\Column(type: Types::TEXT, name: 'content')]
    private string $content = '';

    #[ORM\Column(type: Types::JSON, name: 'editor_value')]
    private array $editorValue = ['blocks' => []];

    #[ORM\Column(type: Types::INTEGER, name: 'version')]
    private int $version = 0;

    #[ORM\Column(type: Types::STRING, length: 40, name: 'reason')]
    private string $reason;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(
        DocumentEntity $document,
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $reason = 'autosave'
    ) {
        $this->id = new Id();
        $this->document = $document;
        $this->workspace = $workspace;
        $this->user = $user;
        $this->reason = trim($reason) ?: 'autosave';
        $this->createdAt = new DateTimeImmutable();
        $this->setSnapshot($document);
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

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getEditorValue(): array
    {
        return $this->editorValue;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function setSnapshot(DocumentEntity $document): self
    {
        $this->title = $document->getTitle()->value;
        $this->content = $document->getContent()->value ?? '';
        $this->editorValue = $document->getEditorValue() ?? ['blocks' => []];
        $this->version = $document->getEditorVersion();
        $this->updatedAt = new DateTimeImmutable();

        return $this;
    }
}
