<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\AbstractMigration;
use Migrations\MySql\Version46810 as Catalogue;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;

/**
 * Admin roles, lot 1, the migration on SQLite: the table, the column, the
 * five roles, and every current administrator made Super administrateur.
 */
final class AdminRoleMigrationTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE user (id BLOB NOT NULL PRIMARY KEY, role INTEGER NOT NULL)');
        $this->connection->insert('user', ['id' => Uuid::uuid4()->getBytes(), 'role' => 1]);
        $this->connection->insert('user', ['id' => Uuid::uuid4()->getBytes(), 'role' => 0]);
        $this->connection->insert('user', ['id' => Uuid::uuid4()->getBytes(), 'role' => 1]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public function testTheMigrationCreatesTheRolesAndKeepsTheAdministratorsAdministrators(): void
    {
        $this->migrate('up');

        $schema = $this->connection->createSchemaManager();
        self::assertTrue($schema->tablesExist(['admin_role']));
        self::assertArrayHasKey('admin_role_id', $schema->listTableColumns('user'));

        $roles = $this->connection->fetchAllAssociative('SELECT name, permissions, is_system FROM admin_role ORDER BY name');
        self::assertSame(
            ['Catalogue IA', 'Facturation', 'Lecture seule', 'Super administrateur', 'Support'],
            array_column($roles, 'name'),
        );
        foreach ($roles as $role) {
            $system = $role['name'] === 'Super administrateur';
            self::assertSame($system ? 1 : 0, (int) $role['is_system'], $role['name']);
            self::assertSame(
                $system ? [] : Catalogue::permissions($role['name']),
                json_decode((string) $role['permissions'], true),
                $role['name'],
            );
        }

        $superId = hex2bin(str_replace('-', '', Catalogue::IDS['Super administrateur']));
        $admins = $this->connection->fetchAllAssociative('SELECT role, admin_role_id FROM user ORDER BY role');
        self::assertNull($admins[0]['admin_role_id'], 'a member gets no role');
        self::assertSame($superId, $admins[1]['admin_role_id']);
        self::assertSame($superId, $admins[2]['admin_role_id'], '(a) of the spec: every admin is Super administrateur');
    }

    public function testTheMigrationIsNotReplayedAndGoesBackDown(): void
    {
        $this->migrate('up');
        $this->migrate('up');
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM admin_role'));

        $this->migrate('down');
        self::assertFalse($this->connection->createSchemaManager()->tablesExist(['admin_role']));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM user WHERE admin_role_id IS NOT NULL'));
    }

    public function testTheMysqlAndSqliteMigrationsShareTheirDescription(): void
    {
        $mysql = $this->migration('MySql');
        self::assertSame($mysql->getDescription(), $this->migration('Sqlite')->getDescription());
        self::assertNotSame('', $mysql->getDescription());
    }

    private function migrate(string $direction): void
    {
        $migration = $this->migration('Sqlite');
        $migration->{$direction}($this->connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function migration(string $platform): AbstractMigration
    {
        require_once dirname(__DIR__, 3) . '/migrations/' . strtolower($platform) . '/Version46810.php';
        $class = 'Migrations\\' . $platform . '\\Version46810';

        return new $class($this->connection, new NullLogger());
    }
}
