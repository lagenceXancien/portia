<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTime;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'learning_mastery_snapshots')]
#[ORM\UniqueConstraint(name: 'UNIQ_LEARNING_MASTERY_GOAL_TARGET', columns: ['goal_id', 'target_key'])]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'goal_id'], name: 'IDX_LEARNING_MASTERY_WORKSPACE_USER_GOAL')]
class LearningMasterySnapshotEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 120, name: 'target_key')]
    private string $targetKey;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'target_label')]
    private string $targetLabel;

    #[ORM\Column(type: Types::SMALLINT, name: 'mastery_score', options: ['default' => 0])]
    private int $masteryScore = 0;

    #[ORM\Column(type: Types::JSON, name: 'evidence_json', nullable: true)]
    private ?array $evidence = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at')]
    private DateTimeInterface $updatedAt;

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
        string $targetKey,
        string $targetLabel,
        int $masteryScore = 0,
        array $evidence = []
    ) {
        $this->id = new Id();
        $this->goal = $goal;
        $this->workspace = $goal->getWorkspace();
        $this->user = $goal->getUser();
        $this->targetKey = trim($targetKey);
        $this->targetLabel = trim($targetLabel);
        $this->masteryScore = max(0, min(100, $masteryScore));
        $this->evidence = $evidence;
        $this->updatedAt = new DateTime();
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

    public function getTargetKey(): string
    {
        return $this->targetKey;
    }

    public function getTargetLabel(): string
    {
        return $this->targetLabel;
    }

    public function getMasteryScore(): int
    {
        return $this->masteryScore;
    }

    public function getEvidence(): array
    {
        return $this->evidence ?? [];
    }

    public function update(int $masteryScore, array $evidence): self
    {
        $this->masteryScore = max(0, min(100, $masteryScore));
        $this->evidence = $evidence;
        $this->updatedAt = new DateTime();
        return $this;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }
}
