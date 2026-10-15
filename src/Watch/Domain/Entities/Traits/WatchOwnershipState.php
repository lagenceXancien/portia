<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Ramsey\Uuid\UuidInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchMode;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

trait WatchOwnershipState
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class)]
    #[ORM\JoinColumn(name: 'folder_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'owner_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $owner;

    #[ORM\Column(type: 'uuid_binary', name: 'legacy_web_monitor_id', nullable: true)]
    private ?UuidInterface $legacyWebMonitorId = null;

    public function __construct(
        WorkspaceEntity $workspace,
        WorkFolderEntity $folder,
        ?UserEntity $owner,
        string $name,
        WatchMode $mode,
        ?WatchConfiguration $configuration = null,
    ) {
        if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('Watch folder must belong to its workspace.');
        }
        $timestamp = new DateTimeImmutable();
        $this->identifier = new Id();
        $this->workspace = $workspace;
        $this->folder = $folder;
        $this->owner = $owner;
        $this->initializeDefinition($name, $mode, $configuration ?? new WatchConfiguration());
        $this->initializeSchedule($timestamp);
        $this->initializeTimestamps($timestamp);
    }

    public function getId(): Id
    {
        return $this->identifier;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getFolder(): WorkFolderEntity
    {
        return $this->folder;
    }

    public function getOwner(): ?UserEntity
    {
        return $this->owner;
    }

    public function getLegacyWebMonitorId(): ?Id
    {
        return $this->legacyWebMonitorId === null ? null : new Id($this->legacyWebMonitorId->toString());
    }

    public function linkLegacyWebMonitor(Id $monitorId): self
    {
        if ($this->legacyWebMonitorId !== null && $this->legacyWebMonitorId->toString() !== (string) $monitorId) {
            throw new InvalidArgumentException('Watch is already linked to another legacy web monitor.');
        }
        $this->legacyWebMonitorId = $monitorId->getValue();
        $this->touch();
        return $this;
    }
}
