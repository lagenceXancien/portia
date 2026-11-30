<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Doctrine\UuidBinaryType;

/**
 * The SQLite migration of the personal favorites, run for real on a database
 * that does not have the table yet, must leave what a fresh install (the ORM
 * mapping) creates: same columns, same unique pair, same indexes and cascades.
 */
final class LibraryItemFavoriteMigrationTest extends TestCase
{
    private const TABLE = 'library_item_favorite';

    public function testTheSqliteMigrationBuildsWhatTheMappingBuilds(): void
    {
        [$connection, $em] = $this->database();
        $fromMapping = $this->describe($connection->createSchemaManager()->introspectTable(self::TABLE));

        $connection->executeStatement('DROP TABLE ' . self::TABLE);
        self::assertFalse($connection->createSchemaManager()->tablesExist([self::TABLE]));

        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version47160.php';
        $migration = new \Migrations\Sqlite\Version47160($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }

        $fromMigration = $this->describe($connection->createSchemaManager()->introspectTable(self::TABLE));
        self::assertSame($fromMapping['columns'], $fromMigration['columns']);
        self::assertSame($fromMapping['foreign'], $fromMigration['foreign']);
        self::assertSame($fromMapping['unique'], $fromMigration['unique']);
        // Names of the indexes the mapping lets Doctrine pick may differ; what they cover may not.
        self::assertSame([], array_diff($fromMapping['indexes'], $fromMigration['indexes']));
        self::assertContains('user_id,workspace_id,created_at', $fromMigration['indexes']);
        self::assertSame(['user_id,library_item_id'], $fromMigration['unique']);
        self::assertSame(
            ['library_item.library_item_id:CASCADE', 'user.user_id:CASCADE', 'workspace.workspace_id:CASCADE'],
            $fromMigration['foreign']
        );

        // Running it again, as a re-run of the migrations would, changes nothing.
        $again = new \Migrations\Sqlite\Version47160($connection, new NullLogger());
        $again->up($connection->createSchemaManager()->introspectSchema());
        self::assertSame([], $again->getSql());
        $em->close();
    }

    public function testBothDriversNameTheSameTableIndexesAndCascades(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['mysql', 'sqlite'] as $driver) {
            $sql = file_get_contents($root . "/migrations/$driver/Version47160.php") ?: '';
            foreach (
                [
                    self::TABLE,
                    'UNIQ_LIBRARY_ITEM_FAVORITE_USER_ITEM',
                    'IDX_LIBRARY_ITEM_FAVORITE_FEED',
                    '(user_id, workspace_id, created_at)',
                    'REFERENCES user (id) ON DELETE CASCADE',
                    'REFERENCES library_item (id) ON DELETE CASCADE',
                    'REFERENCES workspace (id) ON DELETE CASCADE',
                ] as $expected
            ) {
                self::assertStringContainsString($expected, $sql, "$driver migration lacks $expected");
            }
        }
    }

    /** @return array{0:Connection,1:EntityManager} */
    private function database(): array
    {
        $registry = Type::getTypeRegistry();
        if (!$registry->has('uuid_binary')) {
            $registry->register('uuid_binary', new UuidBinaryType());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname(__DIR__, 3) . '/src'],
            isDevMode: true,
            proxyDir: sys_get_temp_dir(),
        );
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $em = new EntityManager($connection, $config);
        $platform = $connection->getDatabasePlatform();
        $platform->registerDoctrineTypeMapping('uuid_binary', 'binary');
        $platform->registerDoctrineTypeMapping('json', \Doctrine\DBAL\Types\Types::JSON);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        return [$connection, $em];
    }

    /** @return array{columns:array<string,string>,foreign:list<string>,unique:list<string>,indexes:list<string>} */
    private function describe(Table $table): array
    {
        $columns = [];
        foreach ($table->getColumns() as $column) {
            $columns[$column->getName()] = $column->getNotnull() ? 'not null' : 'null';
        }
        ksort($columns);

        $foreign = [];
        foreach ($table->getForeignKeys() as $key) {
            $foreign[] = $key->getForeignTableName() . '.' . implode(',', $key->getLocalColumns())
                . ':' . $key->onDelete();
        }
        sort($foreign);

        $unique = $indexes = [];
        foreach ($table->getIndexes() as $index) {
            $columnsOf = implode(',', $index->getColumns());
            if ($index->isPrimary()) {
                continue;
            }
            $index->isUnique() ? $unique[] = $columnsOf : $indexes[] = $columnsOf;
        }
        sort($unique);
        sort($indexes);

        return ['columns' => $columns, 'foreign' => $foreign, 'unique' => $unique, 'indexes' => $indexes];
    }
}
