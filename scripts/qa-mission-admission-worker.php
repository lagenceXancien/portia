<?php
declare(strict_types=1);
// Isolated test process. Never bootstraps the application or contacts a provider.
require dirname(__DIR__) . '/bootstrap/autoload.php';
use AgentWork\Application\MissionMandates;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\DriverManager;
[$script, $database, $mandate, $barrier, $key] = $argv;
if ($database === 'isolated-mysql') {
    if (getenv('AVATAWORK_MYSQL_QUALIFICATION') !== '1' || getenv('ENVIRONMENT') !== 'test' || getenv('DB_NAME') !== 'avatawork_test' || getenv('DB_HOST') !== '127.0.0.1') { throw new RuntimeException('isolated_mysql_only'); }
    $db = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => (int) getenv('DB_PORT'), 'dbname' => 'avatawork_test', 'user' => getenv('DB_USER'), 'password' => getenv('DB_PASSWORD')]);
} else {
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $database]);
    $db->executeStatement('PRAGMA busy_timeout = 100');
}
$store = new MissionStore($db); $service = new MissionMandates($store);
file_put_contents($barrier . '.' . $key, 'ready');
$deadline = microtime(true) + 10;
while (!is_file($barrier)) { if (microtime(true) > $deadline) { throw new RuntimeException('barrier_timeout'); } usleep(10000); }
for ($attempt = 0; $attempt < 30; ++$attempt) {
    try {
        $mission = $service->admit($mandate, 'qa', 'owner', ['credit_cap' => 5], $key,
            fn () => $store->create('mission', 'qa', 'owner', $key, ['credit_cap' => 5]));
        echo 'admitted'; exit(0);
    } catch (MissionException $e) {
        if ($e->reason === 'mandate_requires_renewal') { echo 'budget_blocked'; exit(0); }
        if (!in_array($e->reason, ['concurrent_update_retry', 'concurrent_request_retry'], true)) { throw $e; }
    } catch (\Doctrine\DBAL\Exception\RetryableException $e) {
        // Retry the complete transaction; no partial engagement survives rollback.
    }
    usleep(20000);
}
throw new RuntimeException('concurrency_did_not_converge');
