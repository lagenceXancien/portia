<?php

/**
 * Copies an Avatawork SQLite database into the MySQL database configured in
 * the environment (US-059). Procedure: docs/infrastructure/DATABASE.md.
 *
 *   php scripts/migrate-sqlite-to-mysql.php --sqlite=/path/to/avatawork.sqlite
 *       prints the plan, writes nothing
 *   php scripts/migrate-sqlite-to-mysql.php --sqlite=/path/to/avatawork.sqlite --execute
 *       copies the data in one transaction, then checks row counts and foreign keys
 */

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Database\SqliteToMySqlMigrator;
use Shared\Infrastructure\Database\TableCopier;

$options = getopt('', ['sqlite:', 'execute']);
$path = is_string($options['sqlite'] ?? null) ? (string) realpath($options['sqlite']) : '';
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "Usage: php scripts/migrate-sqlite-to-mysql.php --sqlite=/path/to/database.sqlite [--execute]\n");
    exit(2);
}

/** @var \Psr\Container\ContainerInterface $container */
$container = include dirname(__DIR__) . '/bootstrap/app.php';
$target = $container->get(EntityManagerInterface::class)->getConnection();
if (!$target->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
    fwrite(STDERR, "The target must be MySQL: set DB_DRIVER=mysql and the DB_* variables.\n");
    exit(2);
}

$source = DriverManager::getConnection([
    'driver' => 'pdo_sqlite',
    'path' => $path,
    'driverOptions' => [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY],
]);
$migrator = new SqliteToMySqlMigrator($source, $target, new TableCopier());

$blocked = 0;
$rows = 0;
foreach ($migrator->plan() as $entry) {
    if ($entry['status'] === SqliteToMySqlMigrator::EMPTY) {
        continue;
    }
    $blocked += $entry['status'] === SqliteToMySqlMigrator::BLOCKED ? 1 : 0;
    $rows += $entry['rows'];
    printf("%-8s %-40s %8d row(s) %s\n", $entry['status'], $entry['table'], $entry['rows'], $entry['reason']);
}
printf("Plan: %d row(s) to copy, %d blocked table(s).\n", $rows, $blocked);

if ($blocked > 0) {
    exit(1);
}
if (!array_key_exists('execute', $options)) {
    echo "Dry run: nothing was written. Add --execute to copy the data.\n";
    exit(0);
}

$copied = 0;
foreach ($migrator->migrate() as $line) {
    $copied += $line['target'];
}
printf("Copied: %d row(s), every table has the same count on both sides.\n", $copied);

$orphans = $migrator->orphans();
foreach ($orphans as $foreignKey => $count) {
    printf("ORPHANS %-50s %d row(s) without parent\n", $foreignKey, $count);
}
echo $orphans === [] ? "Foreign keys: no orphan row.\n" : "Foreign keys: orphan rows found, see above.\n";

exit($orphans === [] ? 0 : 1);
