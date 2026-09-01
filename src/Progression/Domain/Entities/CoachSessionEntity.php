<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Progression\Domain\ValueObjects\CoachSessionStatus;
use Progression\Domain\ValueObjects\CoachType;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'coach_sessions')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'goal_id'], name: 'IDX_COACH_SESSIONS_WORKSPACE_USER_GOAL')]
#[ORM\Index(columns: ['goal_id', 'status'], name: 'IDX_COACH_SESSIONS_GOAL_STATUS')]
#[ORM\Index(columns: ['goal_id', 'generated_at'], name: 'IDX_COACH_SESSIONS_GOAL_GENERATED')]
#[ORM\HasLifecycleCallbacks]
class CoachSessionEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::STRING, length: 64, enumType: CoachType::class, name: 'coach_type')]
    private CoachType $coachType;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'session_type')]
    private string $sessionType;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'source_period_start', nullable: true)]
    private ?DateTimeInterface $sourcePeriodStart = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'source_period_end', nullable: true)]
    private ?DateTimeInterface $sourcePeriodEnd = null;

    #[ORM\Column(type: Types::JSON, name: 'content', nullable: true)]
    private ?array $content = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: CoachSessionStatus::class, name: 'status')]
    private CoachSessionStatus $status;

    #[ORM\Column(type: Types::SMALLINT, name: 'relevance_score', nullable: true)]
    private ?int $relevanceScore = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'generated_at')]
    private DateTimeInterface $generatedAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'started_at', nullable: true)]
    private ?DateTimeInterface $startedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'completed_at', nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: LearningGoalEntity::class)]
    #[ORM\JoinColumn(name: 'goal_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private LearningGoalEntity $goal;

    public function __construct(
        LearningGoalEntity $goal,
        string $title,
        string $sessionType,
        ?array $content = null
    ) {
        $this->id = new Id();
        $this->goal = $goal;
        $this->workspace = $goal->getWorkspace();
        $this->user = $goal->getUser();
        $this->title = trim($title);
        $this->coachType = $goal->getCoachType();
        $this->sessionType = trim($sessionType);
        $this->content = $content;
        $this->status = CoachSessionStatus::READY;
        $this->generatedAt = new DateTimeImmutable();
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

    public function getGoal(): LearningGoalEntity
    {
        return $this->goal;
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

    public function getCoachType(): CoachType
    {
        return $this->coachType;
    }

    public function getSessionType(): string
    {
        return $this->sessionType;
    }

    public function getSourcePeriodStart(): ?DateTimeInterface
    {
        return $this->sourcePeriodStart;
    }

    public function getSourcePeriodEnd(): ?DateTimeInterface
    {
        return $this->sourcePeriodEnd;
    }

    public function setSourcePeriod(?DateTimeInterface $start, ?DateTimeInterface $end): self
    {
        $this->sourcePeriodStart = $start === null ? null : DateTime::createFromInterface($start);
        $this->sourcePeriodEnd = $end === null ? null : DateTime::createFromInterface($end);
        return $this;
    }

    public function getContent(): array
    {
        return $this->content ?? [];
    }

    public function setContent(?array $content): self
    {
        $this->content = $content;
        return $this;
    }

    public function getStatus(): CoachSessionStatus
    {
        return $this->status;
    }

    public function setStatus(CoachSessionStatus $status): self
    {
        $this->status = $status;

        if ($status === CoachSessionStatus::STARTED) {
            $this->startedAt = $this->startedAt ?? new DateTime();
        }

        if ($status === CoachSessionStatus::COMPLETED) {
            $this->completedAt = $this->completedAt ?? new DateTime();
        }

        return $this;
    }

    public function getRelevanceScore(): ?int
    {
        return $this->relevanceScore;
    }

    public function setRelevanceScore(?int $relevanceScore): self
    {
        $this->relevanceScore = $relevanceScore;
        return $this;
    }

    public function getGeneratedAt(): DateTimeInterface
    {
        return $this->generatedAt;
    }

    public function getStartedAt(): ?DateTimeInterface
    {
        return $this->startedAt;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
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
