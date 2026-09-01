<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Progression\Domain\ValueObjects\CoachSessionFeedbackRating;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'coach_session_feedback')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'goal_id'], name: 'IDX_COACH_SESSION_FEEDBACK_WORKSPACE_USER_GOAL')]
#[ORM\Index(columns: ['session_id'], name: 'IDX_COACH_SESSION_FEEDBACK_SESSION')]
class CoachSessionFeedbackEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: CoachSessionFeedbackRating::class, name: 'rating')]
    private CoachSessionFeedbackRating $rating;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'difficulty', nullable: true)]
    private ?string $difficulty = null;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'relevance', nullable: true)]
    private ?string $relevance = null;

    #[ORM\Column(type: Types::TEXT, name: 'comment', nullable: true)]
    private ?string $comment = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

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
    #[ORM\JoinColumn(name: 'session_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private CoachSessionEntity $session;

    public function __construct(
        CoachSessionEntity $session,
        CoachSessionFeedbackRating $rating
    ) {
        $this->id = new Id();
        $this->session = $session;
        $this->goal = $session->getGoal();
        $this->workspace = $session->getWorkspace();
        $this->user = $session->getUser();
        $this->rating = $rating;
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

    public function getSession(): CoachSessionEntity
    {
        return $this->session;
    }

    public function getRating(): CoachSessionFeedbackRating
    {
        return $this->rating;
    }

    public function getDifficulty(): ?string
    {
        return $this->difficulty;
    }

    public function setDifficulty(?string $difficulty): self
    {
        $this->difficulty = $difficulty ? trim($difficulty) : null;
        return $this;
    }

    public function getRelevance(): ?string
    {
        return $this->relevance;
    }

    public function setRelevance(?string $relevance): self
    {
        $this->relevance = $relevance ? trim($relevance) : null;
        return $this;
    }

    public function getComment(): ?string
    {
        return $this->comment;
    }

    public function setComment(?string $comment): self
    {
        $this->comment = $comment ? trim($comment) : null;
        return $this;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
