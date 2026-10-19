<?php
declare(strict_types=1);
if (getenv('AVATAWORK_MYSQL_QUALIFICATION') !== '1' || getenv('ENVIRONMENT') !== 'test' || getenv('DB_NAME') !== 'avatawork_test' || getenv('DB_HOST') !== '127.0.0.1') { throw new RuntimeException('isolated_mysql_only'); }
$container = require dirname(__DIR__) . '/bootstrap/app.php';
[$script, $missionId, $barrier, $worker] = $argv;
$store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
$service = $container->get(\AgentWork\Application\MissionCreditCorrections::class);
file_put_contents($barrier . '.' . $worker, 'ready');
$deadline = microtime(true) + 15;
while (!is_file($barrier)) { if (microtime(true) > $deadline) { throw new RuntimeException('barrier_timeout'); } usleep(10000); }
for ($attempt = 0; $attempt < 30; ++$attempt) {
    try {
        $mission = $store->get($missionId);
        $result = $service->record($mission, ['corrected_provider_credits' => 12, 'evidence' => 'simulated:concurrent-refund', 'confirm_overcharge' => true], $mission['owner_id'], 'same-refund');
        echo $result['id']; exit(0);
    } catch (\AgentWork\Domain\MissionException $e) {
        if (!in_array($e->reason, ['concurrent_update_retry', 'concurrent_request_retry'], true)) { throw $e; }
    } catch (\Doctrine\DBAL\Exception\RetryableException $e) {
        // Only retry a rolled-back transaction, never an additional wallet adjustment.
    }
    $container->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
    usleep(20000);
}
throw new RuntimeException('refund_concurrency_did_not_converge');
