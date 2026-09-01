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
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'web_ingestion_job')]
#[ORM\Index(columns: ['workspace_id'], name: 'IDX_WEB_INGESTION_JOB_WORKSPACE')]
#[ORM\Index(columns: ['folder_id'], name: 'IDX_WEB_INGESTION_JOB_FOLDER')]
#[ORM\Index(columns: ['provider_job_id'], name: 'IDX_WEB_INGESTION_JOB_PROVIDER')]
#[ORM\Index(columns: ['status'], name: 'IDX_WEB_INGESTION_JOB_STATUS')]
#[ORM\HasLifecycleCallbacks]
class WebIngestionJobEntity
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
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
    #[ORM\JoinColumn(name: 'folder_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    #[ORM\Column(type: Types::STRING, length: 2048, name: 'url')]
    private string $url;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'provider_job_id', nullable: true)]
    private ?string $providerJobId = null;

    #[ORM\Column(type: Types::JSON, name: 'selected_urls', nullable: true)]
    private ?array $selectedUrls = null;

    #[ORM\Column(type: Types::INTEGER, name: 'page_limit')]
    private int $limit;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'status')]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(type: Types::INTEGER, name: 'credits_used')]
    private int $creditsUsed = 0;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /**
     * @param list<string> $selectedUrls
     * @param array<string,mixed>|null $metadata
     */
    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        WorkFolderEntity $folder,
        string $url,
        int $limit = 25,
        array $selectedUrls = [],
        ?array $metadata = null,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->folder = $folder;
        $this->url = trim($url);
        $this->limit = max(1, $limit);
        $this->selectedUrls = $selectedUrls ?: null;
        $this->metadata = $metadata;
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

    public function getFolder(): WorkFolderEntity
    {
        return $this->folder;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getProviderJobId(): ?string
    {
        return $this->providerJobId;
    }

    public function getSelectedUrls(): array
    {
        return is_array($this->selectedUrls) ? $this->selectedUrls : [];
    }

    public function getLimit(): int
    {
        return $this->limit;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCreditsUsed(): int
    {
        return $this->creditsUsed;
    }

    public function getMetadata(): array
    {
        return is_array($this->metadata) ? $this->metadata : [];
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function markRunning(?string $providerJobId = null, int $creditsUsed = 0): self
    {
        $this->status = self::STATUS_RUNNING;
        $this->providerJobId = $providerJobId ?: $this->providerJobId;
        $this->creditsUsed += max(0, $creditsUsed);

        return $this;
    }

    /**
     * @param array<string,mixed> $metadata
     */
    public function markCompleted(array $metadata = [], int $creditsUsed = 0): self
    {
        $this->status = self::STATUS_COMPLETED;
        $this->creditsUsed += max(0, $creditsUsed);
        $this->metadata = [
            ...$this->getMetadata(),
            ...$metadata,
            'completed_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ];

        return $this;
    }

    public function markFailed(string $message): self
    {
        $this->status = self::STATUS_FAILED;
        $this->metadata = [
            ...$this->getMetadata(),
            'last_error' => mb_substr($message, 0, 1000),
            'failed_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ];

        return $this;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED], true);
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
