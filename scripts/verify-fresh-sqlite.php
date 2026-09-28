<?php

declare(strict_types=1);

use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\PhpFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\RequestHandlers\Installation\SchemeApi;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

$root = dirname(__DIR__);
$directory = $root . '/var/backups';
if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
    throw new RuntimeException('Unable to create the SQLite verification directory.');
}

$path = $directory . '/fresh-sqlite-' . date('Ymd-His')
    . '-' . bin2hex(random_bytes(3)) . '.sqlite';
if (file_exists($path)) {
    throw new RuntimeException('Refusing to overwrite an existing SQLite database.');
}

$_ENV['DB_DRIVER'] = 'sqlite';
$_ENV['SQLITE_PATH'] = $path;
$_ENV['ENVIRONMENT'] = 'test';
$_ENV['DEBUG'] = 'true';
$_ENV['CACHE'] = 'false';
putenv('DB_DRIVER=sqlite');
putenv('SQLITE_PATH=' . $path);
putenv('ENVIRONMENT=test');
putenv('DEBUG=true');
putenv('CACHE=false');

/** @var \Psr\Container\ContainerInterface $container */
$container = include $root . '/bootstrap/app.php';
/** @var EntityManagerInterface $em */
$em = $container->get(EntityManagerInterface::class);
$config = new PhpFile($root . '/config/migrations.php');
$factory = DependencyFactory::fromEntityManager(
    $config,
    new ExistingEntityManager($em)
);

$handler = new SchemeApi($em, $root, $container->get(SafeFileRemover::class));
$method = new ReflectionMethod($handler, 'createFreshSqliteSchema');
$method->invoke($handler, $factory);

$schema = $em->getConnection()->createSchemaManager();
foreach (
    [
        'conversation_generation_run',
        'credit_reservation',
        'privacy_erasure_request',
        'privacy_erasure_outbox',
        'privacy_erasure_asset',
        'privacy_legal_hold',
        'security_audit_head',
        'security_audit_log',
    ] as $table
) {
    if (!$schema->tablesExist([$table])) {
        throw new RuntimeException('Fresh SQLite installation omitted table: ' . $table);
    }
}

$workspaceColumns = $schema->listTableColumns('workspace');
foreach (
    [
        'openai_api_key_ciphertext',
        'openai_api_key_wrapped_dek',
        'anthropic_api_key_ciphertext',
        'anthropic_api_key_wrapped_dek',
    ] as $column
) {
    if (!isset($workspaceColumns[$column])) {
        throw new RuntimeException(
            'Fresh SQLite installation omitted encrypted BYOK column: ' . $column
        );
    }
}

$userColumns = $schema->listTableColumns('user');
if (!isset($userColumns['erased_at'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted the user erasure marker.'
    );
}

$orderIndexes = $schema->listTableIndexes('order');
if (!isset($orderIndexes['uniq_order_payment_proof'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted payment proof uniqueness.'
    );
}

$holdIndexes = $schema->listTableIndexes('privacy_legal_hold');
if (
    !isset($holdIndexes['uniq_privacy_legal_hold_subject'])
    || !$holdIndexes['uniq_privacy_legal_hold_subject']->isUnique()
) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted legal-hold subject uniqueness.'
    );
}

$triggers = $em->getConnection()->fetchFirstColumn(<<<'SQL'
SELECT name
FROM sqlite_master
WHERE type = 'trigger'
  AND name IN ('security_audit_log_no_update', 'security_audit_log_no_delete')
SQL);
sort($triggers);
if (
    $triggers !== [
        'security_audit_log_no_delete',
        'security_audit_log_no_update',
    ]
) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted append-only audit triggers.'
    );
}

foreach ([43400, 44000, 44100, 44200, 44300, 44400] as $version) {
    $recorded = (int) $em->getConnection()->fetchOne(
        'SELECT COUNT(*) FROM migration WHERE version = ?',
        ['Migrations\\Sqlite\\Version' . $version]
    );
    if ($recorded !== 1) {
        throw new RuntimeException(sprintf(
            'Version%d was not recorded after fresh installation.',
            $version
        ));
    }
}

echo sprintf(
    "Fresh SQLite installation verified: %s (%d bytes)\n",
    $path,
    filesize($path) ?: 0,
);
