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
        'security_rate_limit',
        'resource_access_grant',
        'work_folder_closure',
        'access_migration_issue',
        'watch',
        'watch_run',
        'watch_worker_heartbeat',
        'web_ingestion_job',
        'microsoft_tenant_connection',
        'microsoft_workspace_identity',
        'workspace_membership',
        'microsoft_group_role_binding',
        'microsoft_enterprise_onboarding',
        'microsoft_delegated_credential',
        'microsoft_token_secret',
        'microsoft_selected_grant',
        'microsoft_capability_control',
        'sharepoint_site_connection',
        'sharepoint_drive_selection',
        'sharepoint_binding',
        'sharepoint_import_job',
        'sharepoint_document_provenance',
        'sharepoint_source_scope',
        'sharepoint_document_user_access',
        'sharepoint_write_confirmation',
        'sharepoint_write_operation',
        'rag_workspace_connection',
        'rag_assistant_binding',
        'rag_remote_document',
        'rag_remote_operation',
        'rag_usage_metric',
    ] as $table
) {
    if (!$schema->tablesExist([$table])) {
        throw new RuntimeException('Fresh SQLite installation omitted table: ' . $table);
    }
}

$microsoftConnectionColumns = $schema->listTableColumns('microsoft_tenant_connection');
foreach (['delegated_client_id', 'service_client_id'] as $column) {
    if (!isset($microsoftConnectionColumns[$column])) {
        throw new RuntimeException('Fresh SQLite installation omitted Graph application column: ' . $column);
    }
}

$importColumns = $schema->listTableColumns('sharepoint_import_job');
if (!isset($importColumns['next_attempt_at'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted the bounded import retry schedule.',
    );
}

$provenanceColumns = $schema->listTableColumns('sharepoint_document_provenance');
if (!isset($provenanceColumns['source_name'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted SharePoint source_name provenance.',
    );
}
if ($provenanceColumns['data_unit_id']->getNotnull()) {
    throw new RuntimeException(
        'New SharePoint ingestion must not require a local Avatawork data unit.',
    );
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
if (!isset($userColumns['account_origin']) || !isset($userColumns['email'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted the managed-account schema.',
    );
}
if ($userColumns['email']->getNotnull()) {
    throw new RuntimeException(
        'Managed Microsoft accounts require a nullable contact email.',
    );
}

$reservationColumns = $schema->listTableColumns('credit_reservation');
if (!isset($reservationColumns['expiry_policy'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted the credit reservation expiry policy.'
    );
}
if (!isset($reservationColumns['request_fingerprint'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted the reservation request fingerprint.'
    );
}
if (!$reservationColumns['request_fingerprint']->getNotnull()) {
    throw new RuntimeException(
        'Reservation request fingerprints must be non-null.'
    );
}
if (!isset($reservationColumns['provider_result'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted durable provider results.'
    );
}

$watchRunColumns = $schema->listTableColumns('watch_run');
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
    if (!isset($watchRunColumns[$column])) {
        throw new RuntimeException(
            'Fresh SQLite installation omitted watch_run.' . $column
        );
    }
}
$watchRunIndexes = $schema->listTableIndexes('watch_run');
if (!isset($watchRunIndexes['idx_watch_run_monthly_quota'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted the Watch monthly quota index.'
    );
}

$webJobColumns = $schema->listTableColumns('web_ingestion_job');
foreach (
    [
        'credit_reservation_id',
        'sync_lease_token',
        'sync_lease_expires_at',
    ] as $column
) {
    if (!isset($webJobColumns[$column])) {
        throw new RuntimeException(
            'Fresh SQLite installation omitted web_ingestion_job.' . $column
        );
    }
}
$webJobIndexes = $schema->listTableIndexes('web_ingestion_job');
if (!isset($webJobIndexes['idx_web_ingestion_job_sync_lease'])) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted the Web synchronization lease index.'
    );
}
if (
    !isset($webJobIndexes['uniq_web_ingestion_job_reservation'])
    || !$webJobIndexes['uniq_web_ingestion_job_reservation']->isUnique()
) {
    throw new RuntimeException(
        'Fresh SQLite installation omitted Web reservation uniqueness.'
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

foreach (
    [
        43400,
        44000,
        44100,
        44200,
        44300,
        44400,
        44500,
        44700,
        44710,
        44720,
        44730,
        44740,
        44810,
        44900,
        45000,
        45100,
        45200,
        45300,
        45400,
    ] as $version
) {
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
