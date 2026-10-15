<?php
declare(strict_types=1);
if (getenv('AVATAWORK_MYSQL_QUALIFICATION') !== '1' || getenv('ENVIRONMENT') !== 'test' || getenv('DB_NAME') !== 'avatawork_test' || getenv('DB_HOST') !== '127.0.0.1') { throw new RuntimeException('isolated_mysql_only'); }
$container = require dirname(__DIR__) . '/bootstrap/app.php';
[$script, $missionId, $barrier, $worker] = $argv;
$store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
$em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
$mission = $store->get($missionId);
// Both workers intentionally hydrate the same wallet before either admission.
$workspace = $em->find(\Workspace\Domain\Entities\WorkspaceEntity::class, new \Shared\Domain\ValueObjects\Id($mission['workspace_id']));
file_put_contents($barrier . '.' . $worker, 'ready');
$deadline = microtime(true) + 20;
while (!is_file($barrier)) { if (microtime(true) > $deadline) { throw new RuntimeException('barrier_timeout'); } usleep(10000); }
try {
    $container->get(\AgentWork\Application\MissionBilling::class)->reserve($workspace, $mission, 'start', 5);
    echo 'reserved';
} catch (\Ai\Domain\Exceptions\InsufficientCreditsException $e) { echo 'budget_blocked'; }
