<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'web_monitor')]
#[ORM\Index(columns: ['workspace_id'], name: 'IDX_WEB_MONITOR_WORKSPACE')]
#[ORM\Index(columns: ['folder_id'], name: 'IDX_WEB_MONITOR_FOLDER')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_WEB_MONITOR_USER')]
#[ORM\Index(columns: ['status', 'next_check_at'], name: 'IDX_WEB_MONITOR_DUE')]
class WebMonitorEntity
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_FAILED = 'failed';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class)]
    #[ORM\JoinColumn(name: 'folder_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?WorkFolderEntity $folder = null;

    #[ORM\Column(type: Types::STRING, length: 2048, name: 'url')]
    private string $url;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title', nullable: true)]
    private ?string $title;

    #[ORM\Column(type: Types::INTEGER, name: 'frequency_minutes')]
    private int $frequencyMinutes;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'status')]
    private string $status = self::STATUS_ACTIVE;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'last_hash', nullable: true)]
    private ?string $lastHash = null;

    #[ORM\Column(type: Types::TEXT, name: 'last_summary', nullable: true)]
    private ?string $lastSummary = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'last_checked_at', nullable: true)]
    private ?DateTimeInterface $lastCheckedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'next_check_at')]
    private DateTimeInterface $nextCheckAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'updated_at')]
    private DateTimeInterface $updatedAt;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $url,
        ?string $title = null,
        int $frequencyMinutes = 1440,
        ?array $metadata = null,
        ?WorkFolderEntity $folder = null,
    ) {
        $now = new DateTimeImmutable();

        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->url = trim($url);
        $this->title = $title ? mb_substr(trim($title), 0, 255) : null;
        $this->frequencyMinutes = max(15, $frequencyMinutes);
        $this->metadata = $metadata;
        $this->folder = $folder;
        $this->createdAt = $now;
        $this->updatedAt = $now;
        $this->nextCheckAt = $now;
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

    public function getFolder(): ?WorkFolderEntity
    {
        return $this->folder;
    }

    public function setFolder(?WorkFolderEntity $folder): self
    {
        $this->folder = $folder;

        return $this;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getFrequencyMinutes(): int
    {
        return $this->frequencyMinutes;
    }

    public function setFrequencyMinutes(int $frequencyMinutes): self
    {
        $this->frequencyMinutes = max(15, min($frequencyMinutes, 43200));
        $this->updatedAt = new DateTimeImmutable();

        return $this;
    }

    public function getLastHash(): ?string
    {
        return $this->lastHash;
    }

    public function getLastSummary(): ?string
    {
        return $this->lastSummary;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getLastCheckedAt(): ?DateTimeInterface
    {
        return $this->lastCheckedAt;
    }

    public function getNextCheckAt(): DateTimeInterface
    {
        return $this->nextCheckAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt ?? $this->createdAt;
    }

    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function activate(): self
    {
        $this->status = self::STATUS_ACTIVE;
        $this->updatedAt = new DateTimeImmutable();

        return $this;
    }

    public function pause(): self
    {
        $this->status = self::STATUS_PAUSED;
        $this->updatedAt = new DateTimeImmutable();

        return $this;
    }

    public function markChecked(string $hash, string $summary, int $creditsUsed = 0): bool
    {
        $now = new DateTimeImmutable();
        $changed = $this->lastHash !== null && $this->lastHash !== $hash;

        $this->lastHash = $hash;
        $this->lastSummary = $summary;
        $this->lastCheckedAt = $now;
        $this->updatedAt = $now;
        $this->status = self::STATUS_ACTIVE;
        $this->nextCheckAt = $this->nextRun($now);
        $this->metadata = [
            ...(is_array($this->metadata) ? $this->metadata : []),
            'last_credits_used' => $creditsUsed,
            'last_changed_at' => $changed ? $now->format(DATE_ATOM) : ($this->metadata['last_changed_at'] ?? null),
            'last_error' => null,
        ];

        return $changed;
    }

    public function markFailed(string $message): void
    {
        $now = new DateTimeImmutable();

        $this->status = self::STATUS_FAILED;
        $this->lastCheckedAt = $now;
        $this->updatedAt = $now;
        $this->nextCheckAt = $this->nextRun($now);
        $this->metadata = [
            ...(is_array($this->metadata) ? $this->metadata : []),
            'last_error' => mb_substr($message, 0, 1000),
        ];
    }

    private function nextRun(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->add(new DateInterval('PT' . max(15, $this->frequencyMinutes) . 'M'));
    }
}
