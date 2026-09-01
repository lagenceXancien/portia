<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'learning_activity_attempts')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'goal_id'], name: 'IDX_LEARNING_ATTEMPTS_WORKSPACE_USER_GOAL')]
#[ORM\Index(columns: ['session_id', 'created_at'], name: 'IDX_LEARNING_ATTEMPTS_SESSION_CREATED')]
#[ORM\Index(columns: ['activity_id', 'created_at'], name: 'IDX_LEARNING_ATTEMPTS_ACTIVITY_CREATED')]
class LearningActivityAttemptEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::TEXT, name: 'answer_text', nullable: true)]
    private ?string $answerText = null;

    #[ORM\Column(type: Types::JSON, name: 'answer_json', nullable: true)]
    private ?array $answerJson = null;

    #[ORM\Column(type: Types::JSON, name: 'evaluation_json', nullable: true)]
    private ?array $evaluationJson = null;

    #[ORM\Column(type: Types::SMALLINT, name: 'score', nullable: true)]
    private ?int $score = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: LearningEvaluationVerdict::class, name: 'verdict', nullable: true)]
    private ?LearningEvaluationVerdict $verdict = null;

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

    #[ORM\ManyToOne(targetEntity: LearningActivityEntity::class)]
    #[ORM\JoinColumn(name: 'activity_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private LearningActivityEntity $activity;

    public function __construct(
        LearningActivityEntity $activity,
        ?string $answerText = null,
        ?array $answerJson = null
    ) {
        $this->id = new Id();
        $this->activity = $activity;
        $this->session = $activity->getSession();
        $this->goal = $activity->getGoal();
        $this->workspace = $activity->getWorkspace();
        $this->user = $activity->getUser();
        $this->answerText = $answerText ? trim($answerText) : null;
        $this->answerJson = $answerJson;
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

    public function getActivity(): LearningActivityEntity
    {
        return $this->activity;
    }

    public function getAnswerText(): ?string
    {
        return $this->answerText;
    }

    public function getAnswerJson(): array
    {
        return $this->answerJson ?? [];
    }

    public function getEvaluationJson(): array
    {
        return $this->evaluationJson ?? [];
    }

    public function setEvaluation(array $evaluationJson, ?int $score, ?LearningEvaluationVerdict $verdict): self
    {
        $this->evaluationJson = $evaluationJson;
        $this->score = $score;
        $this->verdict = $verdict;
        return $this;
    }

    public function getScore(): ?int
    {
        return $this->score;
    }

    public function getVerdict(): ?LearningEvaluationVerdict
    {
        return $this->verdict;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
