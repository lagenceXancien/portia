<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryAdminRoleRepository;
use User\Application\Services\AdminRoleGuard;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleRefusedException;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Status;

/**
 * Admin roles, lot 3: guardrails 2 (the last active super administrator
 * stays) and 3 (nobody changes their own role), and assigning a role needs
 * admin.roles.manage.
 */
final class AdminRoleGuardTest extends TestCase
{
    private AdminRoleEntity $super;

    private AdminRoleEntity $support;

    private InMemoryAdminRoleRepository $repository;

    private AdminRoleGuard $guard;

    protected function setUp(): void
    {
        $this->super = AdminRoleEntity::superAdministrator();
        $this->support = new AdminRoleEntity('Support', null, [AdminPermission::USERS_MANAGE]);
        $this->repository = new InMemoryAdminRoleRepository($this->super, $this->support);
        $this->guard = new AdminRoleGuard($this->repository);
    }

    public function testGuardrail2TheLastSuperAdministratorKeepsTheRole(): void
    {
        $last = $this->user('last@example.test', $this->super);
        $actor = $this->user('other@example.test', $this->manager());
        $this->repository->holders($last, $actor);

        $this->assertRefused('last_super_admin', fn () => $this->guard->assertAccountChange($actor, $last, $this->support, null));
        $this->assertRefused('last_super_admin', fn () => $this->guard->assertAccountChange($actor, $last, null, null));
    }

    public function testGuardrail2TheLastSuperAdministratorIsNeitherDeactivatedNorDeleted(): void
    {
        $last = $this->user('last@example.test', $this->super);
        $actor = $this->user('other@example.test', $this->manager());
        $this->repository->holders($last, $actor);

        $this->assertRefused('last_super_admin', fn () => $this->guard->assertAccountChange($actor, $last, false, Status::INACTIVE));
        $this->assertRefused('last_super_admin', fn () => $this->guard->assertDeletion($last));
    }

    public function testWithASecondActiveSuperAdministratorTheChangesPass(): void
    {
        $first = $this->user('first@example.test', $this->super);
        $second = $this->user('second@example.test', $this->super);
        $this->repository->holders($first, $second);

        $this->guard->assertAccountChange($second, $first, $this->support, null);
        $this->guard->assertAccountChange($second, $first, false, Status::INACTIVE);
        $this->guard->assertDeletion($first);
        $this->addToAssertionCount(3);
    }

    public function testAnInactiveSuperAdministratorDoesNotCountAsTheLastOne(): void
    {
        $active = $this->user('active@example.test', $this->super);
        $inactive = $this->user('inactive@example.test', $this->super);
        $inactive->setStatus(Status::INACTIVE);
        $this->repository->holders($active, $inactive);

        $this->guard->assertDeletion($inactive);
        $this->assertRefused('last_super_admin', fn () => $this->guard->assertDeletion($active));
    }

    public function testGuardrail3NobodyChangesTheirOwnRole(): void
    {
        $actor = $this->user('self@example.test', $this->super);
        $this->repository->holders($actor, $this->user('other@example.test', $this->super));

        $this->assertRefused('own_role', fn () => $this->guard->assertAccountChange($actor, $actor, $this->support, null));
        $this->assertRefused('own_role', fn () => $this->guard->assertAccountChange($actor, $actor, null, null));

        // The same role sent back, as the form does, is no change.
        $this->guard->assertAccountChange($actor, $actor, $this->super, null);
        $this->guard->assertAccountChange($actor, $actor, false, null);
        $this->addToAssertionCount(2);
    }

    public function testAssigningARoleNeedsTheRightToManageRoles(): void
    {
        $actor = $this->user('support@example.test', $this->support);
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Mem'), new LastName('Ber'));

        $this->assertRefused('roles_manage_required', fn () => $this->guard->assertAccountChange($actor, $member, $this->support, null));

        $this->guard->assertAccountChange($actor, $member, null, Status::INACTIVE);
        $this->addToAssertionCount(1);
    }

    private function manager(): AdminRoleEntity
    {
        return new AdminRoleEntity('Gestion des rôles', null, [AdminPermission::ROLES_MANAGE]);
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
