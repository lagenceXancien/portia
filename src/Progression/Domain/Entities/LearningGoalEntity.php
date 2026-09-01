<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\CoachingFrequency;
use Progression\Domain\ValueObjects\CoachingIntensity;
use Progression\Domain\ValueObjects\GoalStatus;
use Progression\Domain\ValueObjects\GoalType;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'learning_goals')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'status'], name: 'IDX_LEARNING_GOALS_WORKSPACE_USER_STATUS')]
#[ORM\Index(columns: ['workspace_id', 'goal_type'], name: 'IDX_LEARNING_GOALS_WORKSPACE_TYPE')]
#[ORM\Index(columns: ['user_id', 'status'], name: 'IDX_LEARNING_GOALS_USER_STATUS')]
#[ORM\HasLifecycleCallbacks]
class LearningGoalEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::STRING, length: 64, enumType: GoalType::class, name: 'goal_type')]
    private GoalType $goalType;

    #[ORM\Column(type: Types::STRING, length: 64, enumType: CoachType::class, name: 'coach_type')]
    private CoachType $coachType;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'job_title', nullable: true)]
    private ?string $jobTitle = null;

    #[ORM\Column(type: Types::TEXT, name: 'responsibilities', nullable: true)]
    private ?string $responsibilities = null;

    #[ORM\Column(type: Types::STRING, length: 120, name: 'current_level', nullable: true)]
    private ?string $currentLevel = null;

    #[ORM\Column(type: Types::TEXT, name: 'desired_outcome', nullable: true)]
    private ?string $desiredOutcome = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: CoachingFrequency::class, name: 'frequency')]
    private CoachingFrequency $frequency;

    #[ORM\Column(type: Types::STRING, length: 8, name: 'schedule_time', nullable: true)]
    private ?string $scheduleTime = null;

    #[ORM\Column(type: Types::JSON, name: 'schedule_days', nullable: true)]
    private ?array $scheduleDays = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: CoachingIntensity::class, name: 'intensity')]
    private CoachingIntensity $intensity;

    #[ORM\Column(type: Types::JSON, name: 'allowed_source_types', nullable: true)]
    private ?array $allowedSourceTypes = null;

    #[ORM\Column(type: Types::JSON, name: 'excluded_project_ids', nullable: true)]
    private ?array $excludedProjectIds = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: GoalStatus::class, name: 'status')]
    private GoalStatus $status;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\Column(type: Types::BOOLEAN, name: 'notifications_enabled', options: ['default' => true])]
    private bool $notificationsEnabled = true;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'last_notified_at', nullable: true)]
    private ?DateTimeInterface $lastNotifiedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $title,
        GoalType $goalType,
        CoachType $coachType
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->title = trim($title);
        $this->goalType = $goalType;
        $this->coachType = $coachType;
        $this->frequency = CoachingFrequency::MANUAL;
        $this->intensity = CoachingIntensity::STANDARD;
        $this->status = GoalStatus::ACTIVE;
        $this->allowedSourceTypes = self::defaultAllowedSourceTypes();
        $this->createdAt = new DateTimeImmutable();
    }

    /**
     * @return list<string>
     */
    public static function defaultAllowedSourceTypes(): array
    {
        return [
            ActivityLearningSourceType::AI_CONVERSATION->value,
            ActivityLearningSourceType::TASK->value,
            ActivityLearningSourceType::NOTE->value,
            ActivityLearningSourceType::PROJECT->value,
            ActivityLearningSourceType::DOCUMENT->value,
        ];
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

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = trim($title);
        return $this;
    }

    public function getGoalType(): GoalType
    {
        return $this->goalType;
    }

    public function setGoalType(GoalType $goalType): self
    {
        $this->goalType = $goalType;
        return $this;
    }

    public function getCoachType(): CoachType
    {
        return $this->coachType;
    }

    public function setCoachType(CoachType $coachType): self
    {
        $this->coachType = $coachType;
        return $this;
    }

    public function getJobTitle(): ?string
    {
        return $this->jobTitle;
    }

    public function setJobTitle(?string $jobTitle): self
    {
        $this->jobTitle = $jobTitle ? trim($jobTitle) : null;
        return $this;
    }

    public function getResponsibilities(): ?string
    {
        return $this->responsibilities;
    }

    public function setResponsibilities(?string $responsibilities): self
    {
        $this->responsibilities = $responsibilities ? trim($responsibilities) : null;
        return $this;
    }

    public function getCurrentLevel(): ?string
    {
        return $this->currentLevel;
    }

    public function setCurrentLevel(?string $currentLevel): self
    {
        $this->currentLevel = $currentLevel ? trim($currentLevel) : null;
        return $this;
    }

    public function getDesiredOutcome(): ?string
    {
        return $this->desiredOutcome;
    }

    public function setDesiredOutcome(?string $desiredOutcome): self
    {
        $this->desiredOutcome = $desiredOutcome ? trim($desiredOutcome) : null;
        return $this;
    }

    public function getFrequency(): CoachingFrequency
    {
        return $this->frequency;
    }

    public function setFrequency(CoachingFrequency $frequency): self
    {
        $this->frequency = $frequency;
        return $this;
    }

    public function getScheduleTime(): ?string
    {
        return $this->scheduleTime;
    }

    public function setScheduleTime(?string $scheduleTime): self
    {
        $this->scheduleTime = $scheduleTime ? trim($scheduleTime) : null;
        return $this;
    }

    public function getScheduleDays(): array
    {
        return $this->scheduleDays ?? [];
    }

    public function setScheduleDays(?array $scheduleDays): self
    {
        $this->scheduleDays = $scheduleDays ? array_values($scheduleDays) : null;
        return $this;
    }

    public function getIntensity(): CoachingIntensity
    {
        return $this->intensity;
    }

    public function setIntensity(CoachingIntensity $intensity): self
    {
        $this->intensity = $intensity;
        return $this;
    }

    public function getAllowedSourceTypes(): array
    {
        return $this->allowedSourceTypes ?? [];
    }

    public function usesLegacyDefaultSourceTypes(): bool
    {
        $types = $this->getAllowedSourceTypes();
        sort($types);

        $legacy = [
            ActivityLearningSourceType::AI_CONVERSATION->value,
            ActivityLearningSourceType::TASK->value,
        ];
        sort($legacy);

        return $types === $legacy;
    }

    public function setAllowedSourceTypes(?array $allowedSourceTypes): self
    {
        $this->allowedSourceTypes = $allowedSourceTypes !== null ? array_values($allowedSourceTypes) : null;
        return $this;
    }

    public function allowsSourceType(ActivityLearningSourceType $sourceType): bool
    {
        return in_array($sourceType->value, $this->getAllowedSourceTypes(), true);
    }

    public function getExcludedProjectIds(): array
    {
        return $this->excludedProjectIds ?? [];
    }

    public function setExcludedProjectIds(?array $excludedProjectIds): self
    {
        $this->excludedProjectIds = $excludedProjectIds ? array_values($excludedProjectIds) : null;
        return $this;
    }

    public function getStatus(): GoalStatus
    {
        return $this->status;
    }

    public function setStatus(GoalStatus $status): self
    {
        $this->status = $status;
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

    public function isNotificationsEnabled(): bool
    {
        return $this->notificationsEnabled;
    }

    public function setNotificationsEnabled(bool $enabled): self
    {
        $this->notificationsEnabled = $enabled;
        return $this;
    }

    public function getLastNotifiedAt(): ?DateTimeInterface
    {
        return $this->lastNotifiedAt;
    }

    public function setLastNotifiedAt(?DateTimeInterface $lastNotifiedAt): self
    {
        $this->lastNotifiedAt = $lastNotifiedAt;
        return $this;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
