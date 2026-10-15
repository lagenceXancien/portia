<?php
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';
if (getenv('ENVIRONMENT') !== 'test' || getenv('AVATAWORK_E2E_RELEASE_AUTHENTICATED') !== '1' || getenv('AVATAWORK_E2E_DETERMINISTIC_AGENTS') !== '1') { throw new RuntimeException('test_fixture_only'); }
$container = require dirname(__DIR__) . '/bootstrap/app.php';
$store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
$runner = $container->get(\AgentWork\Application\MissionRunner::class);
$count = 0;
foreach ($store->due('run', 10) as $run) { $runner->tick($run['id']); ++$count; }
$container->get(\AgentWork\Application\MissionNotifications::class)->dispatch();
$notified = 0;
foreach ($container->get(\AgentWork\Infrastructure\RuntimeProfile::class)->get('workspace_ids', []) as $workspace) {
    foreach ($store->all('notification', $workspace) as $notification) { if ($notification['status'] === 'done') { ++$notified; } }
}
echo json_encode(['local_simulation' => true, 'runs_checked' => $count, 'notifications_to_null_transport' => $notified], JSON_THROW_ON_ERROR) . PHP_EOL;
