<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Presentation\Authorization\AdminRoleRefusal;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Admin\Api\Users\BackOfficeAccessCheck;
use Presentation\RequestHandlers\Admin\Api\Users\BackOfficeAccessPayload;
use Tests\Support\InMemoryAdminRoleRepository;
use User\Application\Services\AdminRoleAudit;
use User\Application\Services\AdminRoleGuard;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleRefusedException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Admin roles, lot 3: the guardrails as the user API answers them, and the
 * admin.role_assigned event after a change.
 */
final class BackOfficeAccessCheckTest extends TestCase
{
    private AdminRoleEntity $super;

    private AdminRoleEntity $support;

    private InMemoryAdminRoleRepository $roles;

    private AdminRoleAudit&MockObject $audit;

    protected function setUp(): void
    {
        $this->super = AdminRoleEntity::superAdministrator();
        $this->support = new AdminRoleEntity('Support', null, [AdminPermission::USERS_MANAGE]);
        $this->roles = new InMemoryAdminRoleRepository($this->super, $this->support);
        $this->audit = $this->createMock(AdminRoleAudit::class);
    }

    public function testEachRefusalHasItsStatusAndItsCode(): void
    {
        $answers = [
            'system_role' => 409,
            'last_super_admin' => 409,
            'role_in_use' => 409,
            'name_taken' => 409,
            'own_role' => 403,
            'roles_manage_required' => 403,
            'unknown_permission' => 422,
        ];
        foreach ($answers as $reason => $status) {
            $http = (new AdminRoleRefusal())->toHttp(new AdminRoleRefusedException($reason, ['accounts' => 2]));
            self::assertSame($status, $http->statusCode->value, $reason);
            self::assertSame($reason, $http->errorCode);
            self::assertSame(['accounts' => 2], $http->details);
            self::assertStringNotContainsString($reason, $http->getMessage(), 'a sentence, not the code');
        }
    }

    public function testTakingTheLastSuperAdministratorBackAnswers409(): void
    {
        $last = $this->user('last@example.test', $this->super);
        $actor = $this->user('roles@example.test', new AdminRoleEntity('Rôles', null, [AdminPermission::ROLES_MANAGE]));
        $this->roles->holders($last, $actor);

        $this->assertAnswer(409, 'last_super_admin', fn () => $this->check($last)->before($actor, (string) $last->getId(), (object) ['role' => 0]));
        $this->assertAnswer(409, 'last_super_admin', fn () => $this->check($last)->before($actor, (string) $last->getId(), (object) ['status' => 0]));
    }

    public function testAnUnknownRoleAnswers422(): void
    {
        $actor = $this->user('root@example.test', $this->super);
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Mem'), new LastName('Ber'));

        try {
            $this->check($member)->before($actor, (string) $member->getId(), (object) ['admin_role_id' => '0199c0de-0000-7000-8000-000000000099']);
            self::fail('an unknown role was accepted');
        } catch (HttpException $refused) {
            self::assertSame(422, $refused->statusCode->value);
            self::assertSame('admin_role_id', $refused->param);
        }
    }

    public function testTheFormSendingBackTheSameRoleChangesNothing(): void
    {
        $actor = $this->user('support@example.test', $this->support);
        $admin = $this->user('admin@example.test', $this->support);

        [, $before] = $this->check($admin)->before($actor, (string) $admin->getId(), (object) ['role' => 1, 'first_name' => 'X']);

        self::assertSame($this->support, $before);
    }

    public function testGivingARoleAtCreationNeedsTheRightToManageRoles(): void
    {
        $actor = $this->user('support@example.test', $this->support);

        $this->assertAnswer(403, 'roles_manage_required', fn () => $this->check(null)->beforeCreation($actor, (object) ['role' => 1]));
        $this->check(null)->beforeCreation($actor, (object) ['role' => 0, 'admin_role_id' => null]);
    }

    public function testAnAssignmentIsLoggedOnlyWhenTheRoleChanged(): void
    {
        $actor = $this->user('root@example.test', $this->super);
        $target = $this->user('member@example.test', $this->support);
        $this->audit->expects(self::once())->method('roleAssigned')->with($actor, $target, null, $this->support);

        $this->check($target)->after($actor, $target, null);
        $this->check($target)->after($actor, $target, $this->support);
    }

    private function check(?UserEntity $target): BackOfficeAccessCheck
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        if ($target !== null) {
            $users->method('ofId')->willReturn($target);
        }

        return new BackOfficeAccessCheck(
            $users,
            new BackOfficeAccessPayload($this->roles),
            new AdminRoleGuard($this->roles),
            $this->audit,
        );
    }

    private function assertAnswer(int $status, string $code, callable $change): void
    {
        try {
            $change();
            self::fail('the change was accepted: ' . $code);
        } catch (HttpException $refused) {
            self::assertSame($status, $refused->statusCode->value);
            self::assertSame($code, $refused->errorCode);
        }
    }

    private function user(string $email, AdminRoleEntity $role): UserEntity
    {
        $user = new UserEntity(new Email($email), new FirstName('Some'), new LastName('One'));
        $user->setAdminRole($role);

        return $user;
    }
}
