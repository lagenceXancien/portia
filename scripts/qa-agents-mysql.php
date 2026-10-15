<?php
declare(strict_types=1);
if (getenv('AVATAWORK_MYSQL_QUALIFICATION') !== '1' || getenv('ENVIRONMENT') !== 'test' || getenv('DB_NAME') !== 'avatawork_test' || getenv('DB_HOST') !== '127.0.0.1') { throw new RuntimeException('isolated_mysql_only'); }
$root = dirname(__DIR__);
$container = require $root . '/bootstrap/app.php';
$em = $container->get(\Doctrine\ORM\EntityManagerInterface::class); $db = $em->getConnection();
if ($db->createSchemaManager()->listTableNames() !== []) { throw new RuntimeException('empty_test_database_required'); }
$factory = \Doctrine\Migrations\DependencyFactory::fromEntityManager(new \Doctrine\Migrations\Configuration\Migration\PhpFile($root . '/config/migrations.php'), new \Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager($em));
$migrate = static function (?string $version = null) use ($factory): void {
    $output = new \Symfony\Component\Console\Output\BufferedOutput();
    $input = new \Symfony\Component\Console\Input\ArrayInput($version ? ['version' => $version] : []); $input->setInteractive(false);
    echo 'Migrating to ' . ($version ?? 'latest') . PHP_EOL;
    $status = (new \Doctrine\Migrations\Tools\Console\Command\MigrateCommand($factory))->run($input, $output);
    if ($status !== 0) { throw new RuntimeException($output->fetch()); }
    // MySQL DDL commits implicitly. Application work starts with a new connection,
    // never with the transaction nesting left by historical schema migrations.
    $factory->getConnection()->close();
};
$migrate('Migrations\\MySql\\Version46600');
$store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
$legacy = $store->create('mission', 'migration-test', 'legacy-owner', 'legacy', ['configuration' => ['model' => 'fixture'], 'sources' => [], 'charged_credits' => 12.5, 'reservations' => [], 'session_id' => 'session_fixture'], status: 'succeeded');
$op = $store->create('operation', 'migration-test', 'legacy-owner', 'old-effect', ['name' => 'fixture_write', 'arguments' => ['value' => 1], 'result' => ['credits' => 2], 'fingerprint' => \AgentWork\Infrastructure\Persistence\MissionStore::fingerprint(['fixture_write', ['value' => 1], [], []])], $legacy['id'], 'done');
$legacyUser = new \User\Domain\Entities\UserEntity(new \User\Domain\ValueObjects\Email('legacy-billing@example.test'), new \User\Domain\ValueObjects\FirstName('Legacy'), new \User\Domain\ValueObjects\LastName('Billing'));
$legacyWorkspace = $legacyUser->getCurrentWorkspace(); $legacyWorkspace->setCreditCount(new \Billing\Domain\ValueObjects\CreditCount(100));
$em->persist($legacyUser); $em->flush();
$legacyFinancial = $store->create('mission', (string) $legacyWorkspace->getId(), (string) $legacyUser->getId(), 'legacy-billing', ['configuration' => ['model' => 'fixture'], 'sources' => [], 'credit_cap' => 5, 'charged_credits' => null, 'session_id' => null]);
$legacyBilling = $container->get(\AgentWork\Application\MissionBilling::class);
$legacyReservation = $legacyBilling->reserve($legacyWorkspace, $legacyFinancial, 'initial', 5);
$legacyFinancial['payload']['reservations'] = [['id' => $legacyReservation, 'amount' => 5]];
$legacyFinancial['payload']['charged_credits'] = $legacyBilling->settle($legacyWorkspace, $legacyFinancial, 2);
$legacyFinancial['status'] = 'succeeded'; $store->save($legacyFinancial);
$migrate(); $migrate();
$historical = $db->fetchAssociative('SELECT correlation_id, status, actual_credit_count FROM credit_reservation WHERE id = ?', [\Ramsey\Uuid\Uuid::fromString($legacyReservation)->getBytes()], [\Doctrine\DBAL\ParameterType::BINARY]);
if ($historical['correlation_id'] !== $legacyFinancial['id'] . ':initial' || $historical['status'] !== 'settled' || (float) $historical['actual_credit_count'] !== 2.0
    || $legacyBilling->settle($legacyWorkspace, $store->get($legacyFinancial['id']), 5) !== 2.0) { throw new RuntimeException('historical_billing_migration_changed'); }
echo 'Historical Billing correlation and settlement preserved after migration' . PHP_EOL;
$after = $store->get($legacy['id']);
$migratedOperation = $store->get($op['id']);
if ($after['payload']['charged_credits'] !== 12.5 || empty($after['payload']['attempt_id']) || count($store->list('attempt', 'migration-test', $legacy['id'])) !== 1 || $migratedOperation['status'] !== 'done' || empty($migratedOperation['payload']['intent_fingerprint']) || $migratedOperation['payload']['result'] !== ['credits' => 2]) { throw new RuntimeException('legacy_migration_invariant_failed'); }
echo 'Legacy mission and operation preserved' . PHP_EOL;
require $root . '/scripts/qa-mission-credits.php';
$credits = verifyMissionCredits($container);
require __DIR__ . '/qa-mission-settlement-races.php';
echo json_encode(['settlement_races' => verifyMissionSettlementRaces($container)], JSON_THROW_ON_ERROR) . PHP_EOL;
$mandate = (new \AgentWork\Application\MissionMandates($store))->create('qa', 'owner', ['accepted' => true, 'per_mission_cap' => 5, 'total_cap' => 5,
    'expires_at' => time() + 60, 'mission' => ['credit_cap' => 5]], 'mysql-concurrency');
$barrier = getenv('AVATAWORK_E2E_RUNTIME_ROOT') . '/admission-go'; $processes = [];
try {
    foreach (['first', 'second'] as $key) {
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', $root . '/scripts/qa-mission-admission-worker.php', 'isolated-mysql', $mandate['id'], $barrier, $key]);
        $process->setTimeout(20); $process->start(); $processes[] = $process;
    }
    $deadline = microtime(true) + 15;
    while (!is_file($barrier . '.first') || !is_file($barrier . '.second')) {
        foreach ($processes as $process) { if (!$process->isRunning()) { throw new RuntimeException($process->getErrorOutput() . $process->getOutput()); } }
        if (microtime(true) > $deadline) { throw new RuntimeException('mysql_concurrency_barrier_timeout'); }
        usleep(10000);
    }
    file_put_contents($barrier, 'start'); $outcomes = [];
    foreach ($processes as $process) {
        $process->wait(); if (!$process->isSuccessful()) { throw new RuntimeException($process->getErrorOutput()); }
        $outcomes[] = $process->getOutput();
    }
    sort($outcomes);
    if ($outcomes !== ['admitted', 'budget_blocked'] || count($store->list('mission', 'qa')) !== 1 || count($store->list('mandate_use', 'qa')) !== 1 || (float) $store->get($mandate['id'])['payload']['committed'] !== 5.0) { throw new RuntimeException('mysql_concurrent_admission_invariant_failed'); }
} finally {
    foreach ($processes as $process) { if ($process->isRunning()) { $process->stop(); } }
}
$user = new \User\Domain\Entities\UserEntity(new \User\Domain\ValueObjects\Email('concurrent-refund@example.test'), new \User\Domain\ValueObjects\FirstName('Refund'), new \User\Domain\ValueObjects\LastName('Test'));
$workspace = $user->getCurrentWorkspace(); $workspace->setCreditCount(new \Billing\Domain\ValueObjects\CreditCount(100));
$em->persist($user); $em->flush();
$mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'concurrent-refund', ['credit_cap' => 30, 'charged_credits' => null]);
$billing = $container->get(\AgentWork\Application\MissionBilling::class);
$reservation = $billing->reserve($workspace, $mission, 'initial', 30);
$mission['payload']['reservations'] = [['id' => $reservation, 'amount' => 30]];
$mission['payload']['charged_credits'] = $billing->settle($workspace, $mission, 20);
$mission['status'] = 'succeeded'; $mission = $store->save($mission);
$barrier = getenv('AVATAWORK_E2E_RUNTIME_ROOT') . '/refund-go'; $processes = [];
try {
    foreach (['first', 'second'] as $key) {
        $workerRoot = getenv('AVATAWORK_E2E_RUNTIME_ROOT') . '/refund-worker-' . $key;
        mkdir($workerRoot, 0700, true);
        $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'zend.exception_ignore_args=1', $root . '/scripts/qa-mission-refund-worker.php', $mission['id'], $barrier, $key], $root, ['AVATAWORK_E2E_RUNTIME_ROOT' => $workerRoot]);
        $process->setTimeout(60); $process->start(); $processes[] = $process;
    }
    $deadline = microtime(true) + 45;
    while (!is_file($barrier . '.first') || !is_file($barrier . '.second')) {
        foreach ($processes as $process) { if (!$process->isRunning()) { throw new RuntimeException($process->getErrorOutput() . $process->getOutput()); } }
        if (microtime(true) > $deadline) { throw new RuntimeException('mysql_refund_barrier_timeout'); }
        usleep(10000);
    }
    file_put_contents($barrier, 'start'); $refunds = [];
    foreach ($processes as $process) { $process->wait(); if (!$process->isSuccessful()) { throw new RuntimeException($process->getErrorOutput()); } $refunds[] = $process->getOutput(); }
    $persistedBalance = $db->fetchOne('SELECT credit_count FROM workspace WHERE id = ?', [$workspace->getId()->getValue()->getBytes()], [\Doctrine\DBAL\ParameterType::BINARY]);
    if (count(array_unique($refunds)) !== 1 || count($store->list('credit_correction', $mission['workspace_id'], $mission['id'])) !== 1 || $persistedBalance === false || abs((float) $persistedBalance - 88) > 0.000001) { throw new RuntimeException('mysql_concurrent_refund_invariant_failed'); }
} finally {
    foreach ($processes as $process) { if ($process->isRunning()) { $process->stop(); } }
}
require __DIR__ . '/qa-mission-wallet.php';
$wallet = verifyConcurrentMissionWallet($container);
echo json_encode(['database' => $db->getServerVersion(), 'fresh_to_46600' => true, 'legacy_upgrade' => true, 'repeated_migration' => true, 'persisted_billing_checks' => $credits, 'concurrent_admission' => $outcomes, 'concurrent_refund' => ['journal_entries' => 1, 'balance' => 88], 'concurrent_shared_wallet' => $wallet], JSON_THROW_ON_ERROR) . PHP_EOL;
