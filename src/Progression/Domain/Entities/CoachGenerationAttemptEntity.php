<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\CoachGenerationStatus;
use Progression\Domain\ValueObjects\CoachGenerationTrigger;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'coach_generation_attempts')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'goal_id'], name: 'IDX_COACH_GENERATION_WORKSPACE_USER_GOAL')]
#[ORM\Index(columns: ['goal_id', 'status'], name: 'IDX_COACH_GENERATION_GOAL_STATUS')]
#[ORM\Index(columns: ['goal_id', 'created_at'], name: 'IDX_COACH_GENERATION_GOAL_CREATED')]
class CoachGenerationAttemptEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: LearningGoalEntity::class)]
    #[ORM\JoinColumn(name: 'goal_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private LearningGoalEntity $goal;

    #[ORM\ManyToOne(targetEntity: CoachSessionEntity::class)]
    #[ORM\JoinColumn(name: 'session_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?CoachSessionEntity $session = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: CoachGenerationTrigger::class, name: 'trigger_name')]
    private CoachGenerationTrigger $trigger;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: CoachGenerationStatus::class, name: 'status')]
    private CoachGenerationStatus $status = CoachGenerationStatus::RUNNING;

    #[ORM\Column(type: Types::STRING, length: 64, enumType: CoachGenerationReason::class, name: 'reason', nullable: true)]
    private ?CoachGenerationReason $reason = null;

    #[ORM\Column(type: Types::INTEGER, name: 'source_count', options: ['default' => 0])]
    private int $sourceCount = 0;

    #[ORM\Column(type: Types::JSON, name: 'source_type_counts', nullable: true)]
    private ?array $sourceTypeCounts = null;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'context_status', nullable: true)]
    private ?string $contextStatus = null;

    #[ORM\Column(type: Types::STRING, length: 80, name: 'quality_rejection_code', nullable: true)]
    private ?string $qualityRejectionCode = null;

    #[ORM\Column(type: Types::TEXT, name: 'quality_rejection_message', nullable: true)]
    private ?string $qualityRejectionMessage = null;

    #[ORM\Column(type: Types::INTEGER, name: 'evidence_count', options: ['default' => 0])]
    private int $evidenceCount = 0;

    #[ORM\Column(type: Types::JSON, name: 'evidence_type_counts', nullable: true)]
    private ?array $evidenceTypeCounts = null;

    #[ORM\Column(type: Types::INTEGER, name: 'planner_retry_count', options: ['default' => 0])]
    private int $plannerRetryCount = 0;

    #[ORM\Column(type: Types::INTEGER, name: 'session_retry_count', options: ['default' => 0])]
    private int $sessionRetryCount = 0;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'last_stage', nullable: true)]
    private ?string $lastStage = null;

    #[ORM\Column(type: Types::JSON, name: 'diagnostic_events', nullable: true)]
    private ?array $diagnosticEvents = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'source_period_start', nullable: true)]
    private ?DateTimeInterface $sourcePeriodStart = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'source_period_end', nullable: true)]
    private ?DateTimeInterface $sourcePeriodEnd = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'started_at')]
    private DateTimeInterface $startedAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'finished_at', nullable: true)]
    private ?DateTimeInterface $finishedAt = null;

    public function __construct(
        LearningGoalEntity $goal,
        CoachGenerationTrigger $trigger,
        ?DateTimeInterface $periodStart = null,
        ?DateTimeInterface $periodEnd = null
    ) {
        $this->id = new Id();
        $this->workspace = $goal->getWorkspace();
        $this->user = $goal->getUser();
        $this->goal = $goal;
        $this->trigger = $trigger;
        $this->sourcePeriodStart = $periodStart ? DateTime::createFromInterface($periodStart) : null;
        $this->sourcePeriodEnd = $periodEnd ? DateTime::createFromInterface($periodEnd) : null;
        $this->createdAt = new DateTimeImmutable();
        $this->startedAt = new DateTime();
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

    public function getGoal(): LearningGoalEntity
    {
        return $this->goal;
    }

    public function getSession(): ?CoachSessionEntity
    {
        return $this->session;
    }

    public function getTrigger(): CoachGenerationTrigger
    {
        return $this->trigger;
    }

    public function getStatus(): CoachGenerationStatus
    {
        return $this->status;
    }

    public function getReason(): ?CoachGenerationReason
    {
        return $this->reason;
    }

    public function getSourceCount(): int
    {
        return $this->sourceCount;
    }

    /**
     * @return array<string,int>
     */
    public function getSourceTypeCounts(): array
    {
        return $this->sourceTypeCounts ?? [];
    }

    public function getContextStatus(): ?string
    {
        return $this->contextStatus;
    }

    public function getQualityRejectionCode(): ?string
    {
        return $this->qualityRejectionCode;
    }

    public function getQualityRejectionMessage(): ?string
    {
        return $this->qualityRejectionMessage;
    }

    public function getEvidenceCount(): int
    {
        return $this->evidenceCount;
    }

    /**
     * @return array<string,int>
     */
    public function getEvidenceTypeCounts(): array
    {
        return $this->evidenceTypeCounts ?? [];
    }

    public function getPlannerRetryCount(): int
    {
        return $this->plannerRetryCount;
    }

    public function getSessionRetryCount(): int
    {
        return $this->sessionRetryCount;
    }

    public function getLastStage(): ?string
    {
        return $this->lastStage;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function getDiagnosticEvents(): array
    {
        return $this->diagnosticEvents ?? [];
    }

    public function getSourcePeriodStart(): ?DateTimeInterface
    {
        return $this->sourcePeriodStart;
    }

    public function getSourcePeriodEnd(): ?DateTimeInterface
    {
        return $this->sourcePeriodEnd;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getStartedAt(): DateTimeInterface
    {
        return $this->startedAt;
    }

    public function getFinishedAt(): ?DateTimeInterface
    {
        return $this->finishedAt;
    }

    public function publish(CoachSessionEntity $session): self
    {
        $this->session = $session;
        $this->status = CoachGenerationStatus::PUBLISHED;
        $this->reason = null;
        $this->finishedAt = new DateTime();
        return $this;
    }

    /**
     * @param array<string,mixed> $summary
     */
    public function captureContext(array $summary): self
    {
        $this->sourceCount = max(0, (int) ($summary['eligible_source_count'] ?? 0));
        $counts = is_array($summary['source_type_counts'] ?? null) ? $summary['source_type_counts'] : [];
        $this->sourceTypeCounts = array_map('intval', $counts);
        $this->contextStatus = isset($summary['status']) ? (string) $summary['status'] : null;

        return $this;
    }

    /**
     * @param array<string,mixed> $summary
     */
    public function captureEvidencePack(array $summary): self
    {
        $this->evidenceCount = max(0, (int) ($summary['evidence_count'] ?? 0));
        $counts = is_array($summary['evidence_type_counts'] ?? null) ? $summary['evidence_type_counts'] : [];
        $this->evidenceTypeCounts = array_map('intval', $counts);

        return $this;
    }

    public function captureRetries(int $plannerRetryCount, int $sessionRetryCount): self
    {
        $this->plannerRetryCount = max(0, $plannerRetryCount);
        $this->sessionRetryCount = max(0, $sessionRetryCount);

        return $this;
    }

    /**
     * @param array<string,mixed> $context
     */
    public function recordDiagnosticEvent(
        string $stage,
        int $attemptNumber = 1,
        ?string $failureCode = null,
        ?string $failureMessage = null,
        array $context = []
    ): self {
        $this->lastStage = mb_substr($stage, 0, 32);
        $events = $this->diagnosticEvents ?? [];
        $events[] = array_filter([
            'stage' => $stage,
            'attempt_number' => max(1, $attemptNumber),
            'failure_code' => $failureCode,
            'failure_message' => $failureMessage,
            'evidence_count' => $this->evidenceCount,
            'evidence_type_counts' => $this->getEvidenceTypeCounts(),
            'created_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'context' => $context,
        ], static fn(mixed $value): bool => $value !== null && $value !== []);

        $this->diagnosticEvents = array_slice($events, -20);

        return $this;
    }

    public function recordQualityRejection(?string $code, ?string $message): self
    {
        $this->qualityRejectionCode = $code ? mb_substr($code, 0, 80) : null;
        $this->qualityRejectionMessage = $message ? trim($message) : null;

        return $this;
    }

    public function quarantine(CoachGenerationReason $reason): self
    {
        $this->status = CoachGenerationStatus::QUARANTINED;
        $this->reason = $reason;
        $this->finishedAt = new DateTime();
        return $this;
    }

    public function fail(CoachGenerationReason $reason): self
    {
        $this->status = CoachGenerationStatus::FAILED;
        $this->reason = $reason;
        $this->finishedAt = new DateTime();
        return $this;
    }
}
