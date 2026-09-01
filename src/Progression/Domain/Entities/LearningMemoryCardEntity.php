<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'learning_memory_cards')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'goal_id'], name: 'IDX_LEARNING_MEMORY_WORKSPACE_USER_GOAL')]
#[ORM\Index(columns: ['goal_id', 'next_review_at'], name: 'IDX_LEARNING_MEMORY_GOAL_NEXT_REVIEW')]
#[ORM\Index(columns: ['source_session_id'], name: 'IDX_LEARNING_MEMORY_SOURCE_SESSION')]
#[ORM\HasLifecycleCallbacks]
class LearningMemoryCardEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::TEXT, name: 'front')]
    private string $front;

    #[ORM\Column(type: Types::TEXT, name: 'back')]
    private string $back;

    #[ORM\Column(type: Types::TEXT, name: 'context', nullable: true)]
    private ?string $context = null;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'difficulty')]
    private string $difficulty = 'normal';

    #[ORM\Column(type: Types::SMALLINT, name: 'mastery_score', options: ['default' => 0])]
    private int $masteryScore = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'next_review_at', nullable: true)]
    private ?DateTimeInterface $nextReviewAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'last_reviewed_at', nullable: true)]
    private ?DateTimeInterface $lastReviewedAt = null;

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

    #[ORM\ManyToOne(targetEntity: CoachSessionEntity::class)]
    #[ORM\JoinColumn(name: 'source_session_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?CoachSessionEntity $sourceSession = null;

    #[ORM\ManyToOne(targetEntity: LearningActivityEntity::class)]
    #[ORM\JoinColumn(name: 'source_activity_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?LearningActivityEntity $sourceActivity = null;

    public function __construct(
        LearningGoalEntity $goal,
        string $front,
        string $back,
        ?string $context = null,
        ?CoachSessionEntity $sourceSession = null,
        ?LearningActivityEntity $sourceActivity = null
    ) {
        $this->id = new Id();
        $this->goal = $goal;
        $this->workspace = $goal->getWorkspace();
        $this->user = $goal->getUser();
        $this->front = trim($front);
        $this->back = trim($back);
        $this->context = $context ? trim($context) : null;
        $this->sourceSession = $sourceSession;
        $this->sourceActivity = $sourceActivity;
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

    public function getSourceSession(): ?CoachSessionEntity
    {
        return $this->sourceSession;
    }

    public function getSourceActivity(): ?LearningActivityEntity
    {
        return $this->sourceActivity;
    }

    public function getFront(): string
    {
        return $this->front;
    }

    public function getBack(): string
    {
        return $this->back;
    }

    public function getContext(): ?string
    {
        return $this->context;
    }

    public function getDifficulty(): string
    {
        return $this->difficulty;
    }

    public function setDifficulty(string $difficulty): self
    {
        $this->difficulty = trim($difficulty) ?: 'normal';
        return $this;
    }

    public function getMasteryScore(): int
    {
        return $this->masteryScore;
    }

    public function getNextReviewAt(): ?DateTimeInterface
    {
        return $this->nextReviewAt;
    }

    public function getLastReviewedAt(): ?DateTimeInterface
    {
        return $this->lastReviewedAt;
    }

    public function scheduleNextReview(?DateTimeInterface $nextReviewAt): self
    {
        $this->nextReviewAt = $nextReviewAt instanceof DateTimeImmutable
            ? DateTime::createFromInterface($nextReviewAt)
            : $nextReviewAt;
        return $this;
    }

    public function review(int $masteryScore, ?DateTimeInterface $nextReviewAt = null): self
    {
        $this->masteryScore = max(0, min(100, $masteryScore));
        $this->lastReviewedAt = new DateTime();
        $this->nextReviewAt = $nextReviewAt instanceof DateTimeImmutable
            ? DateTime::createFromInterface($nextReviewAt)
            : $nextReviewAt;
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
