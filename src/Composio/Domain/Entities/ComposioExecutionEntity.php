<?php

declare(strict_types=1);

namespace Composio\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One Composio action, once it has been run.
 *
 * Two jobs. It is the only measurement of what an action really costs, which
 * is what a price will eventually be set from — the credit rate is at zero
 * until that is known. And it is what the daily ceiling counts, so a runaway
 * conversation cannot quietly spend a month of quota.
 *
 * The arguments and the result are deliberately absent: they are somebody's
 * mail and documents, and none of that is needed to count or to price.
 */
#[ORM\Entity]
#[ORM\Table(name: 'composio_execution')]
#[ORM\Index(name: 'IDX_COMPOSIO_EXECUTION_WINDOW', columns: ['workspace_id', 'created_at'])]
class ComposioExecutionEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $user;

    #[ORM\Column(name: 'toolkit', type: Types::STRING, length: 64)]
    private string $toolkit;

    #[ORM\Column(name: 'action_slug', type: Types::STRING, length: 128)]
    private string $action;

    #[ORM\Column(name: 'succeeded', type: Types::BOOLEAN)]
    private bool $succeeded;

    #[ORM\Column(name: 'duration_ms', type: Types::INTEGER)]
    private int $durationMs;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    public function __construct(
        WorkspaceEntity $workspace,
        ?UserEntity $user,
        string $toolkit,
        string $action,
        bool $succeeded,
        int $durationMs,
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->toolkit = substr(trim($toolkit), 0, 64);
        $this->action = substr(trim($action), 0, 128);
        $this->succeeded = $succeeded;
        $this->durationMs = max(0, $durationMs);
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

    /** Null once the person has been erased; the count stays meaningful. */
    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getToolkit(): string
    {
        return $this->toolkit;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function hasSucceeded(): bool
    {
        return $this->succeeded;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
