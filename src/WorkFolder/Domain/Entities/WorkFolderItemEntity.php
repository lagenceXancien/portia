<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;

#[ORM\Entity]
#[ORM\Table(name: 'work_folder_item')]
#[ORM\Index(columns: ['folder_id', 'type'], name: 'IDX_WORK_FOLDER_ITEM_FOLDER_TYPE')]
#[ORM\Index(columns: ['folder_id'], name: 'IDX_WORK_FOLDER_ITEM_FOLDER')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_WORK_FOLDER_ITEM_USER')]
#[ORM\HasLifecycleCallbacks]
class WorkFolderItemEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkFolderItemType::class, name: 'type')]
    private WorkFolderItemType $type;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::TEXT, name: 'body', nullable: true)]
    private ?string $body = null;

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_done')]
    private bool $isDone = false;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'due_at', nullable: true)]
    private ?DateTimeInterface $dueAt = null;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class, inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $user = null;

    public function __construct(
        WorkFolderEntity $folder,
        WorkFolderItemType $type,
        string $title,
        ?UserEntity $user = null
    ) {
        $this->id = new Id();
        $this->folder = $folder;
        $this->type = $type;
        $this->title = trim($title);
        $this->user = $user;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getFolder(): WorkFolderEntity
    {
        return $this->folder;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getType(): WorkFolderItemType
    {
        return $this->type;
    }

    public function setType(WorkFolderItemType $type): self
    {
        $this->type = $type;
        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = trim($title);
        return $this;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function setBody(?string $body): self
    {
        $body = $body === null ? '' : self::normalizeBody($body);
        $this->body = $body !== '' ? $body : null;
        return $this;
    }

    private static function normalizeBody(string $body): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($body));
        if ($text === '') {
            return '';
        }

        $text = preg_replace('/^[ \t]*```[a-z0-9_-]*[ \t]*$/mi', '', $text) ?? $text;
        $text = preg_replace('/^[ \t]*#{1,6}[ \t]*(.+?)[ \t]*#*[ \t]*$/mu', '$1', $text) ?? $text;
        $text = preg_replace('/^[ \t]{0,3}>[ \t]?/m', '', $text) ?? $text;
        $text = preg_replace('/^[ \t]*[-*+][ \t]+/m', '- ', $text) ?? $text;
        $text = preg_replace('/^[ \t]*(\d+)[.)][ \t]+/m', '$1. ', $text) ?? $text;
        $text = preg_replace('/!\[([^\]]*)\]\(([^)]+)\)/u', '$1 ($2)', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\(([^)]+)\)/u', '$1 ($2)', $text) ?? $text;
        $text = preg_replace('/\*\*([^*\n]+)\*\*/u', '$1', $text) ?? $text;
        $text = preg_replace('/__([^_\n]+)__/u', '$1', $text) ?? $text;
        $text = preg_replace('/\*([^*\n]+)\*/u', '$1', $text) ?? $text;
        $text = preg_replace('/_([^_\n]+)_/u', '$1', $text) ?? $text;
        $text = preg_replace('/~~([^~\n]+)~~/u', '$1', $text) ?? $text;
        $text = preg_replace('/`([^`\n]+)`/u', '$1', $text) ?? $text;
        $text = preg_replace('/^[ \t]*[-*_]{3,}[ \t]*$/m', '', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    public function isDone(): bool
    {
        return $this->isDone;
    }

    public function setIsDone(bool $isDone): self
    {
        $this->isDone = $isDone;
        return $this;
    }

    public function getDueAt(): ?DateTimeInterface
    {
        return $this->dueAt;
    }

    public function setDueAt(?DateTimeInterface $dueAt): self
    {
        $this->dueAt = $dueAt;
        return $this;
    }

    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    public function setMetadata(?array $metadata): self
    {
        $this->metadata = $metadata;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
