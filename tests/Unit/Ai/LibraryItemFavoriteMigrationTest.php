<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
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
 * The migrations of the personal favorites must leave what a fresh install
 * (the ORM mapping) creates: same columns, same unique pair, same indexes and
 * cascades. SQLite's is run for real on a database without the table; MySQL's
 * generates its SQL against the MySQL platform, with no server.
 */
final class LibraryItemFavoriteMigrationTest extends TestCase
{
    private const TABLE = 'library_item_favorite';

    public function testTheSqliteMigrationBuildsWhatTheMappingBuilds(): void
    {
        [$connection, $em] = $this->database();
        $mapped = $connection->createSchemaManager()->introspectTable(self::TABLE);
        $fromMapping = $this->describe($mapped);

        $connection->executeStatement('DROP TABLE ' . self::TABLE);
        self::assertFalse($connection->createSchemaManager()->tablesExist([self::TABLE]));

        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version47160.php';
        $migration = new \Migrations\Sqlite\Version47160($connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }

        $migrated = $connection->createSchemaManager()->introspectTable(self::TABLE);
        $fromMigration = $this->describe($migrated);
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
        // The mapping names its unique pair and its feed index: so does the migration.
        foreach (['UNIQ_LIBRARY_ITEM_FAVORITE_USER_ITEM', 'IDX_LIBRARY_ITEM_FAVORITE_FEED'] as $name) {
            self::assertTrue($mapped->hasIndex($name), "the mapping names $name");
            self::assertTrue($migrated->hasIndex($name), "the SQLite migration names $name");
            self::assertSame($mapped->getIndex($name)->getColumns(), $migrated->getIndex($name)->getColumns());
        }

        // Running it again, as a re-run of the migrations would, changes nothing.
        $again = new \Migrations\Sqlite\Version47160($connection, new NullLogger());
        $again->up($connection->createSchemaManager()->introspectSchema());
        self::assertSame([], $again->getSql());
        $em->close();
    }

    /**
     * The MySQL migration is run without a database (a MySQL connection that is
     * never opened only lends its platform): the table its SQL creates must be
     * the one the mapping gives a fresh MySQL install, index names included.
     */
    public function testTheMysqlMigrationBuildsWhatTheMappingBuildsOnMysql(): void
    {
        // Port 1: were anything to open the connection, it would fail at once rather than reach a real server.
        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => 1, 'serverVersion' => '8.0.36']
        );
        $mapping = $this->mappingSchema($connection);

        $file = dirname(__DIR__, 3) . '/migrations/mysql/Version47160.php';
        self::assertFileExists($file);
        require_once $file;
        $migration = new \Migrations\MySql\Version47160($connection, new NullLogger());
        $migration->up(new Schema());
        $statements = array_map(static fn ($query): string => $query->getStatement(), $migration->getSql());

        $expected = $this->describeForMysql($mapping->getTable(self::TABLE), $connection->getDatabasePlatform());
        $migrated = $this->describeMysqlStatements($statements);
        self::assertSame($expected, $migrated);
        // Each foreign key column leads an index, as the MySQL suite requires of every table.
        foreach (['user_id', 'library_item_id', 'workspace_id'] as $column) {
            $leading = array_filter(
                [...$migrated['unique'], ...$migrated['indexes']],
                static fn (string $columnsOf): bool => explode(',', $columnsOf)[0] === $column
            );
            self::assertNotEmpty($leading, "no index starts with $column");
        }
        self::assertSame(
            [
                'library_item.library_item_id>id:CASCADE',
                'user.user_id>id:CASCADE',
                'workspace.workspace_id>id:CASCADE',
            ],
            $expected['foreign']
        );
        self::assertSame(['UNIQ_LIBRARY_ITEM_FAVORITE_USER_ITEM' => 'user_id,library_item_id'], $expected['unique']);
        self::assertSame('user_id,workspace_id,created_at', $expected['indexes']['IDX_LIBRARY_ITEM_FAVORITE_FEED']);
        self::assertFalse($connection->isConnected(), 'no MySQL server was needed');

        // On a database that already has the table, as a re-run would find it, it does nothing.
        $again = new \Migrations\MySql\Version47160($connection, new NullLogger());
        $again->up($mapping);
        self::assertSame([], $again->getSql());
    }

    /** @return array{0:Connection,1:EntityManager} */
    private function database(): array
    {
        $this->registerUuidType();
        $config = $this->ormConfiguration();
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $em = new EntityManager($connection, $config);
        $platform = $connection->getDatabasePlatform();
        $platform->registerDoctrineTypeMapping('uuid_binary', 'binary');
        $platform->registerDoctrineTypeMapping('json', \Doctrine\DBAL\Types\Types::JSON);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        return [$connection, $em];
    }

    /** What the mapping creates, built for the connection's platform without opening it. */
    private function mappingSchema(Connection $connection): Schema
    {
        $this->registerUuidType();
        $em = new EntityManager($connection, $this->ormConfiguration());

        return (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
    }

    private function ormConfiguration(): \Doctrine\ORM\Configuration
    {
        return ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname(__DIR__, 3) . '/src'],
            isDevMode: true,
            proxyDir: sys_get_temp_dir(),
        );
    }

    private function registerUuidType(): void
    {
        $registry = Type::getTypeRegistry();
        if (!$registry->has('uuid_binary')) {
            $registry->register('uuid_binary', new UuidBinaryType());
        }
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

    /**
     * The table as MySQL gets it from the mapping: column types, keys and indexes by name.
     *
     * @return array{
     *     columns:array<string,string>,
     *     primary:string,
     *     unique:array<string,string>,
     *     indexes:array<string,string>,
     *     foreign:list<string>
     * }
     */
    private function describeForMysql(Table $table, AbstractPlatform $platform): array
    {
        $columns = [];
        foreach ($table->getColumns() as $column) {
            $type = $column->getType()->getSQLDeclaration($column->toArray(), $platform);
            $columns[$column->getName()] = strtoupper($type) . ($column->getNotnull() ? ' NOT NULL' : '');
        }
        ksort($columns);

        $primary = '';
        $unique = $indexes = [];
        foreach ($table->getIndexes() as $index) {
            $columnsOf = implode(',', $index->getColumns());
            if ($index->isPrimary()) {
                $primary = $columnsOf;
            } elseif ($index->isUnique()) {
                $unique[$index->getName()] = $columnsOf;
            } else {
                $indexes[$index->getName()] = $columnsOf;
            }
        }
        // Doctrine adds an index of its own on a foreign key column (here user_id) even when a
        // wider index already starts with it; MySQL uses the wider one, as the migration does.
        foreach ($indexes as $name => $columnsOf) {
            if (preg_match('/^IDX_[0-9A-F]{16}$/', $name) !== 1) {
                continue; // named in the mapping: kept
            }
            foreach ([...$unique, ...$indexes] as $other) {
                if ($other !== $columnsOf && str_starts_with($other, $columnsOf . ',')) {
                    unset($indexes[$name]);
                    break;
                }
            }
        }
        ksort($unique);
        ksort($indexes);

        $foreign = [];
        foreach ($table->getForeignKeys() as $key) {
            $foreign[] = $key->getForeignTableName() . '.' . implode(',', $key->getLocalColumns())
                . '>' . implode(',', $key->getForeignColumns()) . ':' . $key->onDelete();
        }
        sort($foreign);

        return [
            'columns' => $columns,
            'primary' => $primary,
            'unique' => $unique,
            'indexes' => $indexes,
            'foreign' => $foreign,
        ];
    }

    /**
     * The same description, read from the statements the migration generated:
     * one CREATE TABLE, then one ALTER TABLE per foreign key.
     *
     * @param list<string> $statements
     * @return array{
     *     columns:array<string,string>,
     *     primary:string,
     *     unique:array<string,string>,
     *     indexes:array<string,string>,
     *     foreign:list<string>
     * }
     */
    private function describeMysqlStatements(array $statements): array
    {
        $columns = $unique = $indexes = $foreign = [];
        $primary = '';
        $list = static fn (string $names): string => (string) preg_replace('/\s+/', '', $names);

        $create = (string) array_shift($statements);
        self::assertMatchesRegularExpression('/^CREATE TABLE ' . self::TABLE . ' \(.*\)[^)]*$/s', $create);
        $body = (string) preg_replace('/^[^(]*\((.*)\)[^)]*$/s', '$1', $create);
        // Split on the commas between definitions, not those inside « (a, b) ».
        foreach (preg_split('/,(?![^(]*\))/', $body) ?: [] as $definition) {
            $definition = trim((string) preg_replace('/\s+/', ' ', $definition));
            if (preg_match('/^PRIMARY KEY ?\(([^)]+)\)$/', $definition, $match)) {
                $primary = $list($match[1]);
            } elseif (preg_match('/^UNIQUE INDEX (\w+) \(([^)]+)\)$/', $definition, $match)) {
                $unique[$match[1]] = $list($match[2]);
            } elseif (preg_match('/^INDEX (\w+) \(([^)]+)\)$/', $definition, $match)) {
                $indexes[$match[1]] = $list($match[2]);
            } elseif (preg_match('/^(\w+) (\w+(?:\(\d+\))?)( NOT NULL)?$/', $definition, $match)) {
                $columns[$match[1]] = strtoupper($match[2]) . ($match[3] ?? '');
            } else {
                self::fail("Unread column or index definition: $definition");
            }
        }

        $key = '/^ALTER TABLE ' . self::TABLE . ' ADD CONSTRAINT \w+ FOREIGN KEY \(([^)]+)\) '
            . 'REFERENCES (\w+) \(([^)]+)\) ON DELETE (\w+)$/';
        foreach ($statements as $statement) {
            self::assertSame(1, preg_match($key, $statement, $match), "Unread statement: $statement");
            $foreign[] = $match[2] . '.' . $list($match[1]) . '>' . $list($match[3]) . ':' . $match[4];
        }

        ksort($columns);
        ksort($unique);
        ksort($indexes);
        sort($foreign);

        return [
            'columns' => $columns,
            'primary' => $primary,
            'unique' => $unique,
            'indexes' => $indexes,
            'foreign' => $foreign,
        ];
    }
}
