<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use ArrayIterator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Migrations\Sqlite\Version44200;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Tests\Support\InMemoryAdminRoleRepository;
use User\Application\Services\AdminJournal;
use User\Application\Services\AdminRoleAudit;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Admin roles, lot 5: the back-office log reads the admin.* events of the
 * sealed journal and names the people and the roles behind the pseudonyms.
 */
final class AdminJournalTest extends TestCase
{
    private Connection $connection;

    private SecurityAuditTrail $trail;

    private AdminJournal $journal;

    private UserEntity $root;

    private UserEntity $member;

    private AdminRoleEntity $support;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version44200.php';
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migration = new Version44200($this->connection, new NullLogger());
        $migration->up($this->connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $this->trail = new SecurityAuditTrail(
            $this->connection,
            '0123456789abcdef0123456789abcdef01234567',
            [1 => str_repeat('admin-journal-test', 2)],
            1,
        );

        $this->root = $this->account('Rose', 'root@example.test');
        $this->root->setAdminRole(AdminRoleEntity::superAdministrator());
        $this->member = $this->account('Marc', 'marc@example.test');
        $this->support = new AdminRoleEntity('Support', null, [AdminPermission::USERS_MANAGE]);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('filterByRole')->willReturnSelf();
        $users->method('getIterator')->willReturnCallback(fn () => new ArrayIterator([$this->root, $this->member]));
        $this->journal = new AdminJournal(
            $this->connection,
            $this->trail,
            $users,
            new InMemoryAdminRoleRepository(AdminRoleEntity::superAdministrator(), $this->support),
        );
    }

    public function testTheLogNamesWhoDidWhatOnWhichRoleAndAccount(): void
    {
        $audit = new AdminRoleAudit($this->trail);
        $audit->roleChanged($this->root, $this->support, 'create', ['admin.users.manage'], []);
        $audit->roleAssigned($this->root, $this->member, null, $this->support);
        // Another kind of event never shows here.
        $this->trail->record('user.password_reset', 'success', 'user', (string) $this->member->getId(), 'account', null);

        $entries = $this->journal->page()['entries'];

        self::assertCount(2, $entries);
        [$assigned, $created] = $entries;
        self::assertSame('admin.role_assigned', $assigned['event']);
        self::assertSame('Rose Account', $assigned['actor']['name']);
        self::assertSame('marc@example.test', $assigned['subject']['email']);
        self::assertSame(['previous_role' => null, 'new_role' => 'Support'], $assigned['details']);
        self::assertSame('admin.role_changed', $created['event']);
        self::assertSame('Support', $created['subject']['name']);
        self::assertSame(['admin.users.manage'], $created['details']['added']);
    }

    public function testTheFilterKeepsOneEventAndTheCursorReadsTheNextPage(): void
    {
        $audit = new AdminRoleAudit($this->trail);
        foreach (['create', 'update', 'update'] as $action) {
            $audit->roleChanged($this->root, $this->support, $action, [], []);
        }
        $audit->roleAssigned($this->root, $this->member, null, $this->support);

        $first = $this->journal->page('admin.role_changed', null, 2);
        $second = $this->journal->page('admin.role_changed', $first['next'], 2);

        self::assertCount(2, $first['entries']);
        self::assertNotNull($first['next']);
        self::assertCount(1, $second['entries']);
        self::assertNull($second['next']);
        self::assertSame('create', $second['entries'][0]['details']['action']);
    }

    public function testADeletedRoleKeepsTheNameTheLogWroteWithIt(): void
    {
        $gone = new AdminRoleEntity('Ancien rôle');
        (new AdminRoleAudit($this->trail))->roleChanged($this->root, $gone, 'delete', [], ['admin.plans.view']);

        $entry = $this->journal->page()['entries'][0];

        self::assertNull($entry['subject']);
        self::assertSame('Ancien rôle', $entry['details']['role']);
        self::assertSame(['admin.plans.view'], $entry['details']['removed']);
    }

    private function account(string $firstName, string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName($firstName), new LastName('Account'));
    }
}
