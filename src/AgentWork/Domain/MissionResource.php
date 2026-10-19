<?php
declare(strict_types=1);
namespace AgentWork\Domain;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
final readonly class MissionResource
{
    public function __construct(private Id $id, private WorkspaceEntity $workspace, private UserEntity $owner) {}
    public function getId(): Id { return $this->id; }
    public function getWorkspace(): WorkspaceEntity { return $this->workspace; }
    public function getUser(): UserEntity { return $this->owner; }
}
