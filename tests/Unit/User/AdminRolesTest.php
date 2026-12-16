<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryAdminRoleRepository;
use User\Application\Services\AdminRoleAudit;
use User\Application\Services\AdminRoles;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleRefusedException;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Admin roles, lot 3: the roles screen. Guardrails 1 (system role), 4 (role
 * in use) and 5 (unknown key), and the events of guardrail 6.
 */
final class AdminRolesTest extends TestCase
{
    private InMemoryAdminRoleRepository $repository;

    private AdminRoleAudit&MockObject $audit;

    private AdminRoles $roles;

    private UserEntity $actor;

    private AdminRoleEntity $super;

    protected function setUp(): void
    {
        $this->super = AdminRoleEntity::superAdministrator();
        $this->repository = new InMemoryAdminRoleRepository($this->super);
        $this->audit = $this->createMock(AdminRoleAudit::class);
        $this->roles = new AdminRoles($this->repository, $this->audit);
        $this->actor = $this->user('root@example.test', $this->super);
    }

    public function testARoleIsCreatedWithItsRightsAndTheEventSaysWhichWereAdded(): void
    {
        $this->audit->expects(self::once())->method('roleChanged')->with(
            $this->actor,
            self::isInstanceOf(AdminRoleEntity::class),
            'create',
            ['admin.users.manage', 'admin.users.view'],
            [],
        );

        $role = $this->roles->create($this->actor, 'Comptes', 'Gère les comptes', ['admin.users.manage']);

        self::assertSame(['admin.users.manage', 'admin.users.view'], $role->getPermissions(), 'manage stores view');
        self::assertSame($role, $this->repository->ofName('Comptes'));
        self::assertSame(1, $this->repository->flushes);
    }

    public function testGuardrail1TheSystemRoleIsNeverEditedNorDeleted(): void
    {
        $this->assertRefused('system_role', fn () => $this->roles->update($this->actor, $this->super->getId(), 'Autre', null, null));
        $this->assertRefused('system_role', fn () => $this->roles->update($this->actor, $this->super->getId(), null, null, []));
        $this->assertRefused('system_role', fn () => $this->roles->delete($this->actor, $this->super->getId()));
        self::assertSame(AdminRoleEntity::SYSTEM_NAME, $this->super->getName());
    }

    public function testGuardrail4ARoleStillGivenToAccountsIsNotDeleted(): void
    {
        $support = new AdminRoleEntity('Support', null, [AdminPermission::USERS_MANAGE]);
        $this->repository->add($support)->holders(
            $this->user('a@example.test', $support),
            $this->user('b@example.test', $support),
        );

        try {
            $this->roles->delete($this->actor, $support->getId());
            self::fail('a role in use was deleted');
        } catch (AdminRoleRefusedException $refused) {
            self::assertSame('role_in_use', $refused->reason);
            self::assertSame(['accounts' => 2], $refused->details, 'the count is given');
        }
        self::assertSame($support, $this->repository->ofId($support->getId()));
    }

    public function testAnUnusedRoleIsDeletedAndTheEventListsItsRights(): void
    {
        $billing = new AdminRoleEntity('Facturation', null, [AdminPermission::PLANS_VIEW]);
        $this->repository->add($billing);
        $this->audit->expects(self::once())->method('roleChanged')
            ->with($this->actor, $billing, 'delete', [], ['admin.plans.view']);

        $this->roles->delete($this->actor, $billing->getId());

        self::assertSame(1, $this->repository->count());
    }

    public function testGuardrail5AnUnknownKeyIsRefusedAndNothingChanges(): void
    {
        $support = new AdminRoleEntity('Support', null, [AdminPermission::USERS_VIEW]);
        $this->repository->add($support);

        try {
            $this->roles->update($this->actor, $support->getId(), null, null, ['admin.users.view', 'admin.everything']);
            self::fail('an unknown key was accepted');
        } catch (AdminRoleRefusedException $refused) {
            self::assertSame('unknown_permission', $refused->reason);
            self::assertSame(['permission' => 'admin.everything'], $refused->details);
        }
        self::assertSame(['admin.users.view'], $support->getPermissions());

        $this->assertRefused('unknown_permission', fn () => $this->roles->create($this->actor, 'X', null, ['root']));
    }

    public function testAnUpdateRecordsTheRightsAddedAndRemoved(): void
    {
        $support = new AdminRoleEntity('Support', null, [AdminPermission::USERS_VIEW, AdminPermission::PLANS_VIEW]);
        $this->repository->add($support);
        $this->audit->expects(self::once())->method('roleChanged')->with(
            $this->actor,
            $support,
            'update',
            ['admin.coupons.view'],
            ['admin.plans.view'],
        );

        $this->roles->update($this->actor, $support->getId(), 'Support N1', 'Premier niveau', ['admin.users.view', 'admin.coupons.view']);

        self::assertSame('Support N1', $support->getName());
        self::assertSame('Premier niveau', $support->getDescription());
    }

    public function testTwoRolesCannotShareAName(): void
    {
        $this->repository->add(new AdminRoleEntity('Support'));
        $other = new AdminRoleEntity('Facturation');
        $this->repository->add($other);

        $this->assertRefused('name_taken', fn () => $this->roles->create($this->actor, 'Support', null, []));
        $this->assertRefused('name_taken', fn () => $this->roles->update($this->actor, $other->getId(), 'Support', null, null));
        $this->roles->update($this->actor, $other->getId(), 'Facturation', null, null);
        self::assertSame('Facturation', $other->getName(), 'keeping its own name is fine');
    }

    public function testADuplicateIsNamedAfterItsSourceAndTheSystemCopyIsAnOrdinaryRole(): void
    {
        $support = new AdminRoleEntity('Support', 'N1', [AdminPermission::USERS_MANAGE]);
        $this->repository->add($support);

        $first = $this->roles->duplicate($this->actor, $support->getId());
        $second = $this->roles->duplicate($this->actor, $support->getId());
        $system = $this->roles->duplicate($this->actor, $this->super->getId());

        self::assertSame('Support (copie)', $first->getName());
        self::assertSame('Support (copie) 2', $second->getName());
        self::assertSame($support->getPermissions(), $first->getPermissions());
        self::assertFalse($system->isSystem());
        self::assertTrue($system->allows(AdminPermission::USERS_DELETE), 'every right of today');
    }

    private function assertRefused(string $reason, callable $change): void
    {
        try {
            $change();
            self::fail('the change was accepted: ' . $reason);
        } catch (AdminRoleRefusedException $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }

    private function user(string $email, AdminRoleEntity $role): UserEntity
    {
        $user = new UserEntity(new Email($email), new FirstName('Some'), new LastName('One'));
        $user->setAdminRole($role);

        return $user;
    }
}
