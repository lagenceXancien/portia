<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use AgentWork\Domain\MissionException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\{Email, FirstName, LastName};
use Workspace\Application\WorkspaceRoles;
use Workspace\Domain\Entities\{WorkspaceEntity, WorkspaceMembershipEntity};
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/** Trou n°5 : sans rôle enregistré un membre est éditeur ; seul le propriétaire le change. */
final class WorkspaceRolesTest extends TestCase
{
    private UserEntity $owner;
    private UserEntity $member;
    private WorkspaceEntity $workspace;
    private ?WorkspaceMembershipEntity $stored = null;

    protected function setUp(): void
    {
        $this->owner = new UserEntity(new Email('owner@example.test'), new FirstName('Alice'), new LastName('Owner'));
        $this->workspace = $this->owner->getCurrentWorkspace();
        $this->member = new UserEntity(new Email('member@example.test'), new FirstName('Bob'), new LastName('Member'));
        $this->workspace->addUser($this->member);
    }

    public function testAMemberWithoutARoleIsAnEditorUntilTheOwnerChangesIt(): void
    {
        $roles = $this->roles();
        self::assertSame('editor', $roles->roleOf($this->workspace, $this->member)['role']);

        $roles->set($this->workspace, $this->owner, (string) $this->member->getId(), 'viewer');
        self::assertSame('viewer', $roles->roleOf($this->workspace, $this->member)['role']);

        $roles->set($this->workspace, $this->owner, (string) $this->member->getId(), 'manager');
        self::assertSame(WorkspaceMembershipRole::MANAGER, $this->stored?->getRole());
    }

    public function testOnlyTheOwnerChangesARole(): void
    {
        $this->expectExceptionObject(new MissionException('workspace_owner_required', 403));
        $this->roles()->set($this->workspace, $this->member, (string) $this->member->getId(), 'manager');
    }

    public function testAnUnknownRoleOrPersonIsRefused(): void
    {
        $this->expectExceptionObject(new MissionException('invalid_role', 422));
        $this->roles()->set($this->workspace, $this->owner, (string) $this->member->getId(), 'admin');
    }

    private function roles(): WorkspaceRoles
    {
        $memberships = $this->createMock(WorkspaceMembershipRepositoryInterface::class);
        $memberships->method('findForWorkspaceAndUser')->willReturnCallback(fn () => $this->stored);
        $memberships->method('add')->willReturnCallback(function (WorkspaceMembershipEntity $membership) use ($memberships) {
            $this->stored = $membership;

            return $memberships;
        });

        return new WorkspaceRoles($memberships, $this->createMock(EntityManagerInterface::class));
    }
}
