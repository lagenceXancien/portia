<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\ValueObjects\WatchRunProgress;
use Watch\Domain\ValueObjects\WatchRunQuota;
use Watch\Domain\ValueObjects\WatchRunStatus;

#[ORM\Entity]
#[ORM\Table(name: 'watch_run')]
#[ORM\UniqueConstraint(name: 'UNIQ_WATCH_RUN_IDEMPOTENCY', columns: ['watch_id', 'idempotency_key'])]
#[ORM\UniqueConstraint(name: 'UNIQ_WATCH_RUN_WORKFLOW', columns: ['workflow_id'])]
#[ORM\Index(columns: ['watch_id', 'created_at'], name: 'IDX_WATCH_RUN_HISTORY')]
#[ORM\Index(columns: ['status', 'created_at'], name: 'IDX_WATCH_RUN_STATUS')]
#[ORM\Index(columns: ['pipeline_artifacts_deleted_at', 'completed_at'], name: 'IDX_WATCH_RUN_ARTIFACT_RETENTION')]
#[ORM\Index(
    columns: ['quota_period_start', 'quota_status', 'watch_id'],
    name: 'IDX_WATCH_RUN_MONTHLY_QUOTA',
)]
class WatchRunEntity
{
    public const QUOTA_UNRESERVED = WatchRunQuota::UNRESERVED;
    public const QUOTA_RESERVED = WatchRunQuota::RESERVED;
    public const QUOTA_SETTLED = WatchRunQuota::SETTLED;
    public const QUOTA_RELEASED = WatchRunQuota::RELEASED;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: WatchEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $watch;

    #[ORM\Column(type: Types::STRING, length: 128, name: 'idempotency_key')]
    private string $idempotencyKey;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'workflow_id', nullable: true)]
    private ?string $workflowId;

    #[ORM\Embedded(class: WatchRunProgress::class, columnPrefix: false)]
    private WatchRunProgress $progress;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchRunStatus::class)]
    private WatchRunStatus $status = WatchRunStatus::PENDING;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'trigger_type')]
    private string $trigger;

    /**
     * `usage` is a reserved word in MySQL/MariaDB: the identifier must stay
     * quoted in the mapping, exactly as the migration declares it, otherwise
     * every INSERT fails with a syntax error on MySQL while passing on SQLite.
     *
     * @var array<string,int|float>
     */
    #[ORM\Column(type: Types::JSON, name: '`usage`')]
    private array $usage = [];

    /** @var list<array{code:string,message:string,retryable:bool}> */
    #[ORM\Column(type: Types::JSON)]
    private array $errors = [];

    /** @var array<string,int>|null */
    #[ORM\Column(type: Types::JSON, name: 'queued_stage_attempts', nullable: true)]
    private ?array $queuedStageAttempts = null;

    public function queuedStageAttempts(string $stage): int
    {
        return $this->queuedStageAttempts[$stage] ?? 0;
    }

    public function beginQueuedStage(string $stage): void
    {
        $this->queuedStageAttempts[$stage] = $this->queuedStageAttempts($stage) + 1;
    }

    #[ORM\Embedded(class: WatchRunQuota::class, columnPrefix: false)]
    private WatchRunQuota $quota;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'started_at', nullable: true)]
    private ?DateTimeInterface $startedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'completed_at', nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'pipeline_artifacts_deleted_at', nullable: true)]
    private ?DateTimeInterface $artifactPurgeAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(
        WatchEntity $watch,
        string $idempotencyKey,
        string $trigger = 'scheduled',
        ?string $workflowId = null,
    ) {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            throw new InvalidArgumentException('Run idempotency key cannot be empty.');
        }
        $this->identifier = new Id();
        $this->watch = $watch;
        $this->idempotencyKey = mb_substr($idempotencyKey, 0, 128);
        $this->workflowId = $workflowId === null ? null : mb_substr(trim($workflowId), 0, 255);
        $this->trigger = mb_substr(trim($trigger) ?: 'scheduled', 0, 32);
        $this->createdAt = new DateTimeImmutable();
        $this->progress = new WatchRunProgress();
        $this->quota = new WatchRunQuota($this->createdAt);
    }

    public function getId(): Id
    {
        return $this->identifier;
    }
    public function getWatch(): WatchEntity
    {
        return $this->watch;
    }
    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }
    public function getWorkflowId(): ?string
    {
        return $this->workflowId;
    }
    public function getStatus(): WatchRunStatus
    {
        return $this->status;
    }
    public function getTrigger(): string
    {
        return $this->trigger;
    }
    public function getStage(): string
    {
        return $this->progress->stage();
    }
    public function getDocumentsDiscovered(): int
    {
        return $this->progress->documentsDiscovered();
    }
    public function getDocumentsCollected(): int
    {
        return $this->progress->documentsCollected();
    }
    public function getSignalsCreated(): int
    {
        return $this->progress->signalsCreated();
    }
    /** @return array<string,int|float> */
    public function getUsage(): array
    {
        return $this->usage;
    }
    /** @return list<array{code:string,message:string,retryable:bool}> */
    public function getErrors(): array
    {
        return $this->errors;
    }
    public function getStartedAt(): ?DateTimeInterface
    {
        return $this->startedAt;
    }
    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }
    public function getPipelineArtifactsDeletedAt(): ?DateTimeInterface
    {
        return $this->artifactPurgeAt;
    }
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
    public function getQuotaPeriodStart(): DateTimeInterface
    {
        return $this->quota->periodStart();
    }
    public function getProviderCreditsReserved(): float
    {
        return $this->quota->reservedCredits();
    }
    public function getProviderCreditsCommitted(): float
    {
        return $this->quota->committedCredits();
    }
    public function getQuotaStatus(): string
    {
        return $this->quota->status();
    }
    public function getQuotaExpiresAt(): ?DateTimeInterface
    {
        return $this->quota->expiresAt();
    }
    public function getQuotaSettledAt(): ?DateTimeInterface
    {
        return $this->quota->settledAt();
    }

    public function reserveQuota(
        float $credits,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $expiresAt,
    ): self {
        $this->quota->reserve($credits, $periodStart, $expiresAt);
        return $this;
    }

    public function releaseQuota(?DateTimeImmutable $timestamp = null): self
    {
        $this->quota->release($timestamp);
        return $this;
    }

    public function setQuotaExpiresAt(DateTimeImmutable $expiresAt): self
    {
        $this->quota->setExpiresAt($expiresAt);
        return $this;
    }

    public function settleQuota(float $actualCredits, ?DateTimeImmutable $timestamp = null): self
    {
        $this->quota->settle($actualCredits, $timestamp);
        return $this;
    }

    public function recordProviderAttempt(float $maximumCredits, ?float $actualCredits = null): self
    {
        if ($actualCredits === null) {
            $this->quota->beginProviderAttempt($maximumCredits);
            return $this;
        }
        $this->quota->settleProviderAttempt($maximumCredits, $actualCredits);
        return $this;
    }

    public function setPipelineArtifactsDeletedAt(?DateTimeImmutable $timestamp = null): self
    {
        $this->artifactPurgeAt ??= $timestamp ?? new DateTimeImmutable();
        return $this;
    }

    public function start(): self
    {
        if (in_array($this->status, [WatchRunStatus::PENDING, WatchRunStatus::LAUNCHING], true)) {
            $this->status = WatchRunStatus::RUNNING;
            $this->startedAt ??= new DateTimeImmutable();
        }
        return $this;
    }

    public function beginLaunch(?DateTimeImmutable $timestamp = null): self
    {
        if ($this->status === WatchRunStatus::PENDING) {
            $this->status = WatchRunStatus::LAUNCHING;
            $this->startedAt = $timestamp ?? new DateTimeImmutable();
        }
        return $this;
    }

    public function progress(string $stage, int $discovered = 0, int $collected = 0, int $signals = 0): self
    {
        $this->progress->update($stage, $discovered, $collected, $signals);
        return $this;
    }

    /**
     * Lead paragraph of the briefing, written once the signals are known.
     *
     * @param list<string> $followUps
     */
    public function summarize(?string $summary, array $followUps = []): self
    {
        $this->progress->summarize($summary, $followUps);
        return $this;
    }

    public function getSummary(): ?string
    {
        return $this->progress->summary();
    }
    /** @return list<string> */
    public function getFollowUps(): array
    {
        return $this->progress->followUps();
    }

    public function addError(string $code, string $safeMessage, bool $retryable): self
    {
        $this->errors[] = [
            'code' => mb_substr(trim($code), 0, 64),
            'message' => mb_substr(trim($safeMessage), 0, 1000),
            'retryable' => $retryable,
        ];
        return $this;
    }

    /** @param array<string,int|float> $usage */
    public function complete(WatchRunStatus $status, array $usage = []): self
    {
        $terminal = [
            WatchRunStatus::PARTIAL,
            WatchRunStatus::SUCCEEDED,
            WatchRunStatus::FAILED,
            WatchRunStatus::CANCELLED,
        ];
        if (!in_array($status, $terminal, true)) {
            throw new InvalidArgumentException('Run can only complete with a terminal status.');
        }
        $this->status = $status;
        $this->usage = $usage;
        $this->completedAt = new DateTimeImmutable();
        $this->settleQuota((float) ($usage['provider_credits'] ?? 0), $this->completedAt);
        return $this;
    }
}
