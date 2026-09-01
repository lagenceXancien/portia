<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Progression\Domain\ValueObjects\LearningActivityType;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'learning_activities')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'goal_id'], name: 'IDX_LEARNING_ACTIVITIES_WORKSPACE_USER_GOAL')]
#[ORM\Index(columns: ['session_id', 'position'], name: 'IDX_LEARNING_ACTIVITIES_SESSION_POSITION')]
#[ORM\Index(columns: ['goal_id', 'type'], name: 'IDX_LEARNING_ACTIVITIES_GOAL_TYPE')]
#[ORM\Index(columns: ['goal_id', 'status'], name: 'IDX_LEARNING_ACTIVITIES_GOAL_STATUS')]
#[ORM\HasLifecycleCallbacks]
class LearningActivityEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 64, enumType: LearningActivityType::class, name: 'type')]
    private LearningActivityType $type;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::TEXT, name: 'instruction')]
    private string $instruction;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'interaction_mode')]
    private string $interactionMode;

    #[ORM\Column(type: Types::JSON, name: 'payload_json', nullable: true)]
    private ?array $payload = null;

    #[ORM\Column(type: Types::JSON, name: 'hidden_rubric_json', nullable: true)]
    private ?array $hiddenRubric = null;

    #[ORM\Column(type: Types::INTEGER, name: 'position', options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: LearningActivityStatus::class, name: 'status')]
    private LearningActivityStatus $status;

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
    #[ORM\JoinColumn(name: 'session_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private CoachSessionEntity $session;

    public function __construct(
        CoachSessionEntity $session,
        LearningActivityType $type,
        string $title,
        string $instruction,
        string $interactionMode,
        array $payload = [],
        array $hiddenRubric = [],
        int $position = 0
    ) {
        $this->id = new Id();
        $this->session = $session;
        $this->goal = $session->getGoal();
        $this->workspace = $session->getWorkspace();
        $this->user = $session->getUser();
        $this->type = $type;
        $this->title = trim($title);
        $this->instruction = trim($instruction);
        $this->interactionMode = trim($interactionMode);
        $this->payload = $payload;
        $this->hiddenRubric = $hiddenRubric;
        $this->position = $position;
        $this->status = LearningActivityStatus::READY;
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

    public function getType(): LearningActivityType
    {
        return $this->type;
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

    public function getInstruction(): string
    {
        return $this->instruction;
    }

    public function setInstruction(string $instruction): self
    {
        $this->instruction = trim($instruction);
        return $this;
    }

    public function getInteractionMode(): string
    {
        return $this->interactionMode;
    }

    public function getPayload(): array
    {
        return $this->payload ?? [];
    }

    public function setPayload(?array $payload): self
    {
        $this->payload = $payload;
        return $this;
    }

    public function getHiddenRubric(): array
    {
        return $this->hiddenRubric ?? [];
    }

    public function setHiddenRubric(?array $hiddenRubric): self
    {
        $this->hiddenRubric = $hiddenRubric;
        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): self
    {
        $this->position = $position;
        return $this;
    }

    public function getStatus(): LearningActivityStatus
    {
        return $this->status;
    }

    public function setStatus(LearningActivityStatus $status): self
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

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
