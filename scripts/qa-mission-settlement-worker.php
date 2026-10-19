<?php
declare(strict_types=1);
if (getenv('ENVIRONMENT') !== 'test' || getenv('AVATAWORK_E2E_RELEASE_AUTHENTICATED') !== '1' || !getenv('AVATAWORK_E2E_RUNTIME_ROOT')) { throw new RuntimeException('isolated_harness_only'); }
$container = require dirname(__DIR__) . '/bootstrap/app.php';
[$script, $missionId, $barrier, $worker, $action] = $argv;
$em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
$store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
file_put_contents($barrier . '.' . $worker, 'ready');
$deadline = microtime(true) + 30;
while (!is_file($barrier)) { if (microtime(true) > $deadline) { throw new RuntimeException('barrier_timeout'); } usleep(10000); }
for ($attempt = 0; $attempt < 30; ++$attempt) {
    try {
        $mission = $store->get($missionId);
        $workspace = $em->find(\Workspace\Domain\Entities\WorkspaceEntity::class, new \Shared\Domain\ValueObjects\Id($mission['workspace_id']));
        if ($action === 'release') {
            $container->get(\Billing\Domain\Services\CreditReservationService::class)->release($mission['payload']['reservations'][0]['id'], $workspace);
        } else {
            $container->get(\AgentWork\Application\MissionBilling::class)->settle($workspace, $mission, $action === 'settle15' ? 15 : 20);
        }
        echo 'completed'; exit(0);
    } catch (\Doctrine\DBAL\Exception\RetryableException $error) {
        // The transaction rolled back. Re-read its outcome before any retry.
        $em->clear(); usleep(20000);
    }
}
throw new RuntimeException('settlement_race_did_not_converge');
