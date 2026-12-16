<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Migrations\Sqlite\Version46950;
use Migrations\Sqlite\Version46970;
use Migrations\Sqlite\Version46980;
use Migrations\Sqlite\Version47170;
use Psr\Log\NullLogger;
use User\Domain\Entities\UserEntity;

/** The tables of Portia on the person's computer, in SQLite, built by the shipped migrations. */
trait CompanionDatabase
{
    /** @param null|string $path a file the application can open too; in memory when null */
    private function companionDatabase(?string $path = null): Connection
    {
        $db = DriverManager::getConnection(
            $path === null ? ['driver' => 'pdo_sqlite', 'memory' => true] : ['driver' => 'pdo_sqlite', 'path' => $path]
        );
        $db->executeStatement('CREATE TABLE user (id BLOB PRIMARY KEY, first_name VARCHAR(80), last_name VARCHAR(80), email VARCHAR(255), status SMALLINT)');
        $db->executeStatement('CREATE TABLE workspace (id BLOB PRIMARY KEY)');
        $root = dirname(__DIR__, 2);
        require_once $root . '/migrations/sqlite/Version46950.php';
        $migration = new Version46950($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
        $db->executeStatement('CREATE TABLE work_folder (id BLOB PRIMARY KEY, name VARCHAR(255))');
        require_once $root . '/migrations/sqlite/Version46980.php';
        $projects = new Version46980($db, new NullLogger());
        $projects->up(new Schema());
        foreach ($projects->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
        require_once $root . '/migrations/sqlite/Version46970.php';
        $columns = new Version46970($db, new NullLogger());
        $columns->up($db->createSchemaManager()->introspectSchema());
        foreach ($columns->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }
        require_once $root . '/migrations/sqlite/Version47170.php';
        $parked = new Version47170($db, new NullLogger());
        $parked->up($db->createSchemaManager()->introspectSchema());
        foreach ($parked->getSql() as $query) {
            $db->executeStatement($query->getStatement());
        }

        return $db;
    }

    private function insertPerson(Connection $db, UserEntity $user, int $status = 1): void
    {
        $db->insert('user', [
            'id' => $user->getId()->getValue()->getBytes(),
            'first_name' => (string) $user->getFirstName()->value,
            'last_name' => (string) $user->getLastName()->value,
            'email' => (string) $user->getEmail()->value,
            'status' => $status,
        ], ['id' => ParameterType::BINARY]);
    }
}
