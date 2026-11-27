<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Migrations\Sqlite\Version44200;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Application\Services\AdminRoleAudit;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Admin roles, lot 3, guardrail 6: every change of a role and every
 * assignment is written to the sealed security log, here a real one.
 */
final class AdminRoleAuditTest extends TestCase
{
    private Connection $connection;

    private AdminRoleAudit $audit;

    private UserEntity $actor;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version44200.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migration = new Version44200($this->connection, new NullLogger());
        $migration->up($this->connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $this->audit = new AdminRoleAudit(new SecurityAuditTrail(
            $this->connection,
            '0123456789abcdef0123456789abcdef01234567',
            [1 => str_repeat('admin-role-audit-', 2)],
            1,
        ));
        $this->actor = new UserEntity(new Email('root@example.test'), new FirstName('Root'), new LastName('Admin'));
        $this->actor->setAdminRole(AdminRoleEntity::superAdministrator());
    }

    public function testAChangedRoleIsLoggedWithTheRightsAddedAndRemoved(): void
    {
        $role = new AdminRoleEntity('Support', null, [AdminPermission::USERS_MANAGE]);

        $this->audit->roleChanged($this->actor, $role, 'update', ['admin.users.manage'], ['admin.plans.view']);

        $row = $this->rows('admin.role_changed')[0];
        self::assertSame('admin_role', $row['subject_type']);
        self::assertSame('update', $row['metadata']['action']);
        self::assertSame('Support', $row['metadata']['role_label']);
        self::assertSame('users.manage', $row['metadata']['added']);
        self::assertSame('plans.view', $row['metadata']['removed']);
    }

    public function testEveryRightOfTheCatalogueFitsTheLog(): void
    {
        $all = array_map(static fn (AdminPermission $permission): string => $permission->value, AdminPermission::cases());
        $role = new AdminRoleEntity('Tout', null, AdminPermission::cases());

        $this->audit->roleChanged($this->actor, $role, 'create', $all, []);

        $metadata = $this->rows('admin.role_changed')[0]['metadata'];
        $logged = [];
        foreach ($metadata as $key => $value) {
            if ($key === 'added' || str_starts_with($key, 'added.')) {
                self::assertLessThanOrEqual(256, strlen($value));
                $logged = [...$logged, ...explode(',', $value)];
            }
        }
        self::assertCount(count($all), $logged, 'nothing is cut');
    }

    public function testAnAssignmentIsLoggedWithTheRoleBeforeAndAfter(): void
    {
        $target = new UserEntity(new Email('member@example.test'), new FirstName('Mem'), new LastName('Ber'));
        $support = new AdminRoleEntity('Support');

        $this->audit->roleAssigned($this->actor, $target, null, $support);

        $row = $this->rows('admin.role_assigned')[0];
        self::assertSame('account', $row['subject_type']);
        self::assertNull($row['metadata']['previous_role']);
        self::assertSame((string) $support->getId(), $row['metadata']['new_role']);
    }

    /** @return list<array{subject_type: string, metadata: array<string, mixed>}> */
    private function rows(string $event): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT subject_type, metadata FROM security_audit_log WHERE event_type = ?',
            [$event],
        );
        self::assertNotSame([], $rows, 'the event was written');

        return array_map(static fn (array $row): array => [
            'subject_type' => (string) $row['subject_type'],
            'metadata' => json_decode((string) $row['metadata'], true, flags: JSON_THROW_ON_ERROR),
        ], $rows);
    }
}
