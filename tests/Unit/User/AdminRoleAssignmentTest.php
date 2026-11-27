<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Affiliate\Domain\Repositories\AffiliateRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Domain\ValueObjects\Id;
use User\Application\CommandHandlers\CreateUserCommandHandler;
use User\Application\CommandHandlers\UpdateUserCommandHandler;
use User\Application\Commands\CreateUserCommand;
use User\Application\Commands\UpdateUserCommand;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleNotFoundException;
use User\Domain\Exceptions\AdminRoleRequiredException;
use User\Domain\Repositories\AdminRoleRepositoryInterface;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use User\Infrastructure\Services\EmailChecker;

/**
 * Admin roles, lot 1: how an account gets or loses its back-office role
 * through the user commands. No default role ever gives everything.
 */
final class AdminRoleAssignmentTest extends TestCase
{
    private AdminRoleEntity $support;

    private AdminRoleEntity $super;

    protected function setUp(): void
    {
        $this->support = new AdminRoleEntity('Support', null, [AdminPermission::USERS_MANAGE]);
        $this->super = AdminRoleEntity::superAdministrator();
    }

    public function testANewAccountWithTheAdminFlagButNoRoleIsRefused(): void
    {
        $command = new CreateUserCommand('new@example.test', 'New', 'Admin');
        $command->setRole(Role::ADMIN->value);

        $this->expectException(AdminRoleRequiredException::class);
        $this->createHandler()->handle($command);
    }

    public function testANewAccountTakesTheRoleItIsGiven(): void
    {
        $command = new CreateUserCommand('support@example.test', 'Sup', 'Port');
        $command->setRole(Role::ADMIN->value);
        $command->setAdminRoleId((string) $this->support->getId());

        $user = $this->createHandler()->handle($command);

        self::assertSame($this->support, $user->getAdminRole());
        self::assertTrue($user->isAdmin());
        self::assertTrue($user->canAdmin(AdminPermission::USERS_VIEW));
        self::assertFalse($user->canAdmin(AdminPermission::PLANS_VIEW));
    }

    public function testTheFirstAccountOfAPlatformIsSuperAdministrator(): void
    {
        $command = new CreateUserCommand('first@example.test', 'First', 'Admin');
        $command->setRole(Role::ADMIN->value);
        $command->grantSystemAdminRole();

        $user = $this->createHandler()->handle($command);

        self::assertSame($this->super, $user->getAdminRole());
        self::assertTrue($user->canAdmin(AdminPermission::ROLES_MANAGE));
    }

    public function testAnUnknownRoleIsRefused(): void
    {
        $command = new CreateUserCommand('x@example.test', 'X', 'Y');
        $command->setAdminRoleId((string) new Id());

        $this->expectException(AdminRoleNotFoundException::class);
        $this->createHandler()->handle($command);
    }

    public function testAnExistingAdministratorKeepsItsRoleWhenOnlyItsNameChanges(): void
    {
        $user = $this->user();
        $user->setAdminRole($this->support);
        // The current form sends the whole model back, role included.
        $command = new UpdateUserCommand($user);
        $command->setFirstName('Renamed');
        $command->setRole(Role::ADMIN->value);

        $this->updateHandler()->handle($command);

        self::assertSame($this->support, $user->getAdminRole());
        self::assertSame('Renamed', $user->getFirstName()->value);
    }

    public function testTakingTheAdminFlagBackTakesTheRoleBack(): void
    {
        $user = $this->user();
        $user->setAdminRole($this->support);
        $command = new UpdateUserCommand($user);
        $command->setRole(Role::USER->value);

        $this->updateHandler()->handle($command);

        self::assertNull($user->getAdminRole());
        self::assertFalse($user->isAdmin());
    }

    public function testANullRoleIdMeansNoBackOffice(): void
    {
        $user = $this->user();
        $user->setAdminRole($this->support);
        $command = new UpdateUserCommand($user);
        $command->setAdminRoleId(null);

        $this->updateHandler()->handle($command);

        self::assertNull($user->getAdminRole());
        self::assertSame(Role::USER, $user->getRole());
    }

    public function testPromotingAMemberWithoutARoleIsRefused(): void
    {
        $command = new UpdateUserCommand($this->user());
        $command->setRole(Role::ADMIN->value);

        $this->expectException(AdminRoleRequiredException::class);
        $this->updateHandler()->handle($command);
    }

    private function createHandler(): CreateUserCommandHandler
    {
        $checker = $this->createMock(EmailChecker::class);
        $checker->method('isValid')->willReturn(true);

        return new CreateUserCommandHandler(
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(AffiliateRepositoryInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $checker,
            $this->roles(),
        );
    }

    private function updateHandler(): UpdateUserCommandHandler
    {
        return new UpdateUserCommandHandler(
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(EventDispatcherInterface::class),
            $this->roles(),
        );
    }

    private function roles(): AdminRoleRepositoryInterface
    {
        $roles = $this->createMock(AdminRoleRepositoryInterface::class);
        $roles->method('systemRole')->willReturn($this->super);
        $roles->method('ofId')->willReturnCallback(function (Id $id): AdminRoleEntity {
            if ($id->equals($this->support->getId())) {
                return $this->support;
            }
            if ((string) $id === AdminRoleEntity::SYSTEM_ID) {
                return $this->super;
            }
            throw new AdminRoleNotFoundException($id);
        });

        return $roles;
    }

    private function user(): UserEntity
    {
        return new UserEntity(new Email('someone@example.test'), new FirstName('Some'), new LastName('One'));
    }
}
