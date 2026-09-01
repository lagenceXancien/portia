<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'fal_kling_voice')]
#[ORM\Index(columns: ['workspace_id', 'source_type', 'source_hash'], name: 'IDX_FAL_KLING_VOICE_SOURCE')]
#[ORM\HasLifecycleCallbacks]
class FalKlingVoiceEntity
{
    public const STATUS_READY = 'ready';
    public const STATUS_FAILED = 'failed';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, name: 'source_type', length: 32)]
    private string $sourceType;

    #[ORM\Column(type: Types::STRING, name: 'source_id', length: 255, nullable: true)]
    private ?string $sourceId;

    #[ORM\Column(type: Types::STRING, name: 'source_hash', length: 64)]
    private string $sourceHash;

    #[ORM\Column(type: Types::STRING, name: 'fal_voice_id', length: 255)]
    private string $falVoiceId;

    #[ORM\Column(type: Types::TEXT, name: 'sample_url')]
    private string $sampleUrl;

    #[ORM\Column(type: Types::STRING, name: 'label', length: 255)]
    private string $label;

    #[ORM\Column(type: Types::STRING, name: 'status', length: 32)]
    private string $status;

    #[ORM\Column(type: Types::TEXT, name: 'failure_message', nullable: true)]
    private ?string $failureMessage = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $sourceType,
        ?string $sourceId,
        string $sourceHash,
        string $falVoiceId,
        string $sampleUrl,
        string $label,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->sourceType = $sourceType;
        $this->sourceId = $sourceId;
        $this->sourceHash = $sourceHash;
        $this->falVoiceId = $falVoiceId;
        $this->sampleUrl = $sampleUrl;
        $this->label = $label;
        $this->status = self::STATUS_READY;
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

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function getSourceId(): ?string
    {
        return $this->sourceId;
    }

    public function getSourceHash(): string
    {
        return $this->sourceHash;
    }

    public function getFalVoiceId(): string
    {
        return $this->falVoiceId;
    }

    public function getSampleUrl(): string
    {
        return $this->sampleUrl;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getFailureMessage(): ?string
    {
        return $this->failureMessage;
    }

    public function markFailed(string $message): void
    {
        $this->status = self::STATUS_FAILED;
        $this->failureMessage = $message;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
