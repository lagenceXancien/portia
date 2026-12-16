<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Migrations\MySql\Version47100 as Catalogue;
use PHPUnit\Framework\TestCase;
use Shared\Domain\Exceptions\InvalidValueException;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\AdminRoleRequiredException;
use User\Domain\Exceptions\SystemAdminRoleImmutableException;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

require_once dirname(__DIR__, 3) . '/migrations/mysql/Version47100.php';

/** Admin roles, lot 1: the model. A right is a key, a role a list of keys, the system role has them all. */
final class AdminRoleEntityTest extends TestCase
{
    public function testTheCatalogueHasViewAndManageForEveryModuleAndNineSensitiveActions(): void
    {
        $keys = array_map(static fn (AdminPermission $permission): string => $permission->value, AdminPermission::cases());
        foreach (AdminPermission::MODULES as $module) {
            self::assertContains('admin.' . $module . '.view', $keys);
            self::assertContains('admin.' . $module . '.manage', $keys);
            self::assertArrayHasKey($module, AdminPermission::LABELS, 'every module has a label');
        }
        foreach (AdminPermission::SENSITIVE as $key) {
            self::assertContains($key, $keys);
            self::assertArrayHasKey($key, AdminPermission::LABELS, 'every sensitive action has a label');
        }
        self::assertCount(18, AdminPermission::MODULES);
        // The eighth, admin.audit.view, came with the back-office log (lot 5); the ninth,
        // admin.limits.bypass, frees an account from its plan limits (24/11).
        self::assertCount(9, AdminPermission::SENSITIVE);
        self::assertCount(18 * 2 + 9, AdminPermission::cases());
        self::assertSame('Delete an account', AdminPermission::LABELS['admin.users.delete']);
    }

    public function testManageImpliesViewAndTheSystemRoleAllowsEverything(): void
    {
        $role = new AdminRoleEntity('Comptes', null, [AdminPermission::USERS_MANAGE]);

        self::assertTrue($role->allows(AdminPermission::USERS_MANAGE));
        self::assertTrue($role->allows(AdminPermission::USERS_VIEW), 'manage stands for view');
        self::assertFalse($role->allows(AdminPermission::USERS_DELETE), 'a sensitive action is never implied');
        self::assertFalse($role->allows(AdminPermission::PLANS_VIEW));
        self::assertSame(['admin.users.manage', 'admin.users.view'], $role->getPermissions(), 'manage stores view too');

        $super = AdminRoleEntity::superAdministrator();
        self::assertTrue($super->isSystem());
        foreach (AdminPermission::cases() as $permission) {
            self::assertTrue($super->allows($permission), $permission->value);
        }
        self::assertSame([], $super->getPermissions(), 'the list of the system role is never stored');
    }

    public function testTheSystemRoleCannotChange(): void
    {
        $super = AdminRoleEntity::superAdministrator();

        $this->expectException(SystemAdminRoleImmutableException::class);
        $super->setPermissions([AdminPermission::USERS_VIEW]);
    }

    public function testTheNameIsRequiredAndBounded(): void
    {
        $this->expectException(InvalidValueException::class);
        new AdminRoleEntity(str_repeat('x', 65));
    }

    public function testAnAccountIsAdminIfAndOnlyIfItHasARole(): void
    {
        $user = new UserEntity(new Email('someone@example.test'), new FirstName('Some'), new LastName('One'));
        self::assertFalse($user->isAdmin());
        self::assertFalse($user->canAdmin(AdminPermission::DASHBOARD_VIEW));

        $user->setAdminRole(new AdminRoleEntity('Lecture', null, [AdminPermission::DASHBOARD_VIEW]));
        self::assertTrue($user->isAdmin(), 'giving a role raises the flag');
        self::assertSame(Role::ADMIN, $user->getRole());
        self::assertTrue($user->canAdmin(AdminPermission::DASHBOARD_VIEW));
        self::assertFalse($user->canAdmin(AdminPermission::DASHBOARD_MANAGE));

        $user->setRole(Role::USER);
        self::assertNull($user->getAdminRole(), 'taking the flag back takes the role back');
        self::assertFalse($user->canAdmin(AdminPermission::DASHBOARD_VIEW));

        $user->setAdminRole(null);
        self::assertSame(Role::USER, $user->getRole());

        $this->expectException(AdminRoleRequiredException::class);
        $user->setRole(Role::ADMIN);
    }

    public function testTheTemplatesFollowTheSpecification(): void
    {
        $reader = Catalogue::permissions('Lecture seule');
        self::assertCount(18, $reader, 'read-only sees every module and manages none');
        self::assertSame([], array_filter($reader, static fn (string $key): bool => str_ends_with($key, '.manage')));

        $billing = Catalogue::permissions('Facturation');
        self::assertContains('admin.plans.manage', $billing);
        self::assertContains('admin.users.view', $billing);
        self::assertNotContains('admin.users.manage', $billing);
        self::assertNotContains('admin.feedback.view', $billing);

        $support = Catalogue::permissions('Support');
        self::assertContains('admin.users.manage', $support);
        self::assertContains('admin.workspaces.manage', $support);
        self::assertNotContains('admin.coupons.view', $support);

        $catalogue = Catalogue::permissions('Catalogue IA');
        self::assertContains('admin.agents.manage', $catalogue);
        self::assertContains('admin.plans.view', $catalogue);
        self::assertNotContains('admin.orders.view', $catalogue);

        foreach (Catalogue::TEMPLATES as $name => $template) {
            foreach (Catalogue::permissions($name) as $key) {
                self::assertNotNull(AdminPermission::tryFrom($key), $name . ' holds an unknown key ' . $key);
                self::assertNotContains($key, AdminPermission::SENSITIVE, $name . ' holds a sensitive action');
            }
            self::assertSame(18, strlen($template['grid']), $name);
        }
    }
}
