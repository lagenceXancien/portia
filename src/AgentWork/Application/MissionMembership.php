<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
final class MissionMembership
{
    public function __construct(private EntityManagerInterface $em, private WorkspaceMembershipRepositoryInterface $memberships) {}
    public function assert(WorkspaceEntity $workspace, UserEntity $user): void
    {
        if ($workspace->getOwner()->getId()->equals($user->getId())) { return; }
        $membership = $this->memberships->findForWorkspaceAndUser($workspace->getId(), $user->getId());
        if ($membership !== null) { $this->em->refresh($membership); }
        // Un membre invité n'a que l'ancienne adhésion (workspace_user) : sans ligne
        // d'adhésion, comme le reste des accès, il est membre. Une ligne révoquée refuse.
        if ($membership === null ? !$workspace->hasUser($user) : !$membership->isActive()) { throw new MissionException('workspace_access_revoked', 403); }
    }
}
