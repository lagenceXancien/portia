<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\PhpFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\RequestHandlers\Installation\SchemeApi;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$driver = strtolower((string) (
    getopt('', ['driver:'])['driver']
    ?? 'sqlite'
));
if (!in_array($driver, ['mysql', 'sqlite'], true)) {
    throw new RuntimeException('Expected --driver=mysql or --driver=sqlite.');
}

if ($driver === 'mysql') {
    $database = trim((string) getenv('DB_NAME'));
    if (
        getenv('AVATAWORK_MIGRATION_TEST') !== '1'
        || !str_ends_with($database, '_upgrade_test')
    ) {
        throw new RuntimeException(
            'MySQL upgrade verification requires an isolated *_upgrade_test database.'
        );
    }
} else {
    $directory = $root . '/var/backups';
    if (
        !is_dir($directory)
        && !mkdir($directory, 0700, true)
        && !is_dir($directory)
    ) {
        throw new RuntimeException(
            'Unable to create the SQLite verification directory.'
        );
    }

    $database = $directory . '/upgrade-sqlite-' . date('Ymd-His')
        . '-' . bin2hex(random_bytes(3)) . '.sqlite';
    if (file_exists($database)) {
        throw new RuntimeException(
            'Refusing to overwrite an existing SQLite upgrade database.'
        );
    }

    setEnvironment('DB_DRIVER', 'sqlite');
    setEnvironment('SQLITE_PATH', $database);
    setEnvironment('ENVIRONMENT', 'test');
    setEnvironment('DEBUG', 'false');
    setEnvironment('CACHE', 'false');
}

/** @var \Psr\Container\ContainerInterface $container */
$container = include $root . '/bootstrap/app.php';
/** @var EntityManagerInterface $entityManager */
$entityManager = $container->get(EntityManagerInterface::class);
$connection = $entityManager->getConnection();
$configuration = new PhpFile($root . '/config/migrations.php');
$factory = DependencyFactory::fromEntityManager(
    $configuration,
    new ExistingEntityManager($entityManager)
);

if ($connection->createSchemaManager()->listTableNames() !== []) {
    throw new RuntimeException(
        'Upgrade verification requires a new, empty database.'
    );
}

if ($driver === 'mysql') {
    migrateTo($factory, 'Migrations\\MySql\\Version44800');
    $migrationClass = Migrations\MySql\Version44810::class;
} else {
    createCurrentSqliteSchema($entityManager, $factory, $root);
    $migrationClass = Migrations\Sqlite\Version44810::class;
    executeMigration($connection, $migrationClass, 'down');
    $connection->delete('migration', [
        'version' => $migrationClass,
    ]);
    $factory = DependencyFactory::fromEntityManager(
        new PhpFile($root . '/config/migrations.php'),
        new ExistingEntityManager($entityManager)
    );
}

assertPreUpgradeState($connection);
[$runId, $reservationId] = insertLegacyRows($connection, $driver);
migrateTo($factory, $migrationClass);
assertUpgradedState(
    $connection,
    $migrationClass,
    $runId,
    $reservationId,
);

echo sprintf(
    "Watch quota upgrade verified on complete %s schema: %s.\n",
    $driver,
    $database,
);

function setEnvironment(string $name, string $value): void
{
    $_ENV[$name] = $value;
    putenv($name . '=' . $value);
}

function migrateTo(
    DependencyFactory $factory,
    string $version,
): void {
    $input = new ArrayInput(['version' => $version]);
    $input->setInteractive(false);
    $output = new BufferedOutput();
    $status = (new MigrateCommand($factory))->run($input, $output);

    if ($status !== 0) {
        throw new RuntimeException(trim($output->fetch()));
    }
}

function createCurrentSqliteSchema(
    EntityManagerInterface $entityManager,
    DependencyFactory $factory,
    string $root,
): void {
    $handler = new SchemeApi($entityManager, $root);
    $method = new ReflectionMethod($handler, 'createFreshSqliteSchema');
    $method->invoke($handler, $factory);
}

/**
 * @param class-string<AbstractMigration> $migrationClass
 */
function executeMigration(
    Connection $connection,
    string $migrationClass,
    string $direction,
): void {
    /** @var AbstractMigration $migration */
    $migration = new $migrationClass($connection, new NullLogger());
    $schema = $connection->createSchemaManager()->introspectSchema();
    if ($direction === 'down') {
        $migration->down($schema);
    } else {
        $migration->up($schema);
    }

    foreach ($migration->getSql() as $query) {
        $connection->executeStatement(
            $query->getStatement(),
            $query->getParameters(),
            $query->getTypes(),
        );
    }
}

function assertPreUpgradeState(Connection $connection): void
{
    $schema = $connection->createSchemaManager()->introspectSchema();
    foreach (
        [
            'quota_period_start',
            'provider_credits_reserved',
            'provider_credits_committed',
            'quota_status',
            'quota_expires_at',
            'quota_settled_at',
        ] as $column
    ) {
        assertCondition(
            !$schema->getTable('watch_run')->hasColumn($column),
            'Pre-upgrade watch_run already contains ' . $column
        );
    }
    assertCondition(
        !$schema->getTable('web_ingestion_job')
            ->hasColumn('credit_reservation_id'),
        'Pre-upgrade Web job already contains a reservation.'
    );
    assertCondition(
        !$schema->getTable('credit_reservation')
            ->hasColumn('expiry_policy'),
        'Pre-upgrade credit reservation already contains an expiry policy.'
    );
}

/**
 * @return array{0:string,1:string}
 */
function insertLegacyRows(
    Connection $connection,
    string $driver,
): array {
    $runId = random_bytes(16);
    $reservationId = random_bytes(16);
    $foreignKeyToggle = $driver === 'mysql'
        ? ['SET FOREIGN_KEY_CHECKS = 0', 'SET FOREIGN_KEY_CHECKS = 1']
        : ['PRAGMA foreign_keys = OFF', 'PRAGMA foreign_keys = ON'];
    $connection->executeStatement($foreignKeyToggle[0]);

    try {
        $usageColumn = $driver === 'mysql' ? '`usage`' : 'usage';
        $connection->insert('watch_run', [
            'id' => $runId,
            'watch_id' => random_bytes(16),
            'idempotency_key' => 'upgrade-run',
            'workflow_id' => 'upgrade-workflow',
            'status' => 'succeeded',
            'trigger_type' => 'manual',
            'stage' => 'completed',
            'documents_discovered' => 1,
            'documents_collected' => 1,
            'signals_created' => 1,
            $usageColumn => json_encode(
                ['provider_credits' => 7],
                JSON_THROW_ON_ERROR
            ),
            'errors' => '[]',
            'started_at' => '2026-07-29 10:00:00',
            'completed_at' => '2026-07-29 10:05:00',
            'created_at' => '2026-07-29 10:00:00',
        ]);
        $connection->insert('credit_reservation', [
            'id' => $reservationId,
            'workspace_id' => random_bytes(16),
            'correlation_id' => 'upgrade-reservation',
            'operation' => 'watch.upgrade',
            'model' => 'migration-test',
            'estimated_credit_count' => 7,
            'actual_credit_count' => 7,
            'status' => 'settled',
            'created_at' => '2026-07-29 10:00:00',
            'expires_at' => '2026-07-29 10:10:00',
            'settled_at' => '2026-07-29 10:05:00',
        ]);
    } finally {
        $connection->executeStatement($foreignKeyToggle[1]);
    }

    return [$runId, $reservationId];
}

function assertUpgradedState(
    Connection $connection,
    string $migrationClass,
    string $runId,
    string $reservationId,
): void {
    $schema = $connection->createSchemaManager()->introspectSchema();
    $run = $schema->getTable('watch_run');
    $job = $schema->getTable('web_ingestion_job');
    $reservation = $schema->getTable('credit_reservation');

    foreach (
        [
            'quota_period_start',
            'provider_credits_reserved',
            'provider_credits_committed',
            'quota_status',
            'quota_expires_at',
            'quota_settled_at',
        ] as $column
    ) {
        assertCondition(
            $run->hasColumn($column),
            'Missing watch_run.' . $column
        );
    }
    assertCondition(
        $run->hasIndex('IDX_WATCH_RUN_MONTHLY_QUOTA'),
        'Missing Watch monthly quota index.'
    );

    foreach (
        [
            'credit_reservation_id',
            'sync_lease_token',
            'sync_lease_expires_at',
        ] as $column
    ) {
        assertCondition(
            $job->hasColumn($column),
            'Missing web_ingestion_job.' . $column
        );
    }
    assertCondition(
        $job->hasIndex('IDX_WEB_INGESTION_JOB_SYNC_LEASE'),
        'Missing Web ingestion synchronization lease index.'
    );
    assertCondition(
        $job->hasIndex('UNIQ_WEB_INGESTION_JOB_RESERVATION')
            && $job->getIndex(
                'UNIQ_WEB_INGESTION_JOB_RESERVATION'
            )->isUnique(),
        'Missing unique Web ingestion reservation index.'
    );
    assertCondition(
        $reservation->hasColumn('expiry_policy'),
        'Missing credit_reservation.expiry_policy'
    );
    assertCondition(
        $reservation->hasColumn('request_fingerprint')
            && $reservation->getColumn(
                'request_fingerprint'
            )->getNotnull(),
        'credit_reservation.request_fingerprint must be non-null'
    );
    assertCondition(
        $reservation->hasColumn('provider_result'),
        'Missing credit_reservation.provider_result'
    );

    $fingerprint = $connection->fetchOne(
        'SELECT request_fingerprint FROM credit_reservation WHERE id = ?',
        [$reservationId],
    );
    assertCondition(
        is_string($fingerprint)
            && preg_match('/^[a-f0-9]{64}$/', $fingerprint) === 1,
        'Legacy credit reservation fingerprint was not backfilled.'
    );

    $backfill = $connection->fetchAssociative(
        'SELECT quota_period_start, provider_credits_reserved, '
            . 'provider_credits_committed, quota_status '
            . 'FROM watch_run WHERE id = ?',
        [$runId],
    );
    assertCondition($backfill !== false, 'Backfilled run was not found.');
    assertCondition(
        str_starts_with(
            (string) $backfill['quota_period_start'],
            '2026-07-01'
        ),
        'Quota period was not backfilled to the UTC month start.'
    );
    assertCondition(
        (float) $backfill['provider_credits_reserved'] === 0.0,
        'Legacy run unexpectedly reserved credits.'
    );
    assertCondition(
        (float) $backfill['provider_credits_committed'] === 7.0,
        'Legacy provider usage was not committed.'
    );
    assertCondition(
        $backfill['quota_status'] === 'settled',
        'Legacy provider usage was not marked settled.'
    );
    assertCondition(
        (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM migration WHERE version = ?',
            [$migrationClass],
        ) === 1,
        'Version44810 was not recorded after the upgrade.'
    );
}

function assertCondition(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
