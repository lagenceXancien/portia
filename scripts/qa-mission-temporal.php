<?php
declare(strict_types=1);
if (getenv('ENVIRONMENT') !== 'test' || getenv('AVATAWORK_E2E_RELEASE_AUTHENTICATED') !== '1'
    || getenv('AVATAWORK_E2E_DETERMINISTIC_AGENTS') !== '1') { throw new RuntimeException('isolated_temporal_only'); }
$container = require dirname(__DIR__) . '/bootstrap/app.php';
$store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
$action = $argv[1] ?? '';
if ($action === 'create') {
    $em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
    $workspace = $em->find(\Workspace\Domain\Entities\WorkspaceEntity::class, new \Shared\Domain\ValueObjects\Id($argv[2] ?? ''));
    $user = $em->find(\User\Domain\Entities\UserEntity::class, new \Shared\Domain\ValueObjects\Id($argv[3] ?? ''));
    if (!$workspace || !$user) { throw new RuntimeException('temporal_fixture_identity_missing'); }
    $mission = $container->get(\AgentWork\Application\MissionService::class)->create($workspace, $user,
        ['model' => 'avatawork-e2e-agent', 'prompt' => 'Mission durable Temporal simulée', 'credit_cap' => 0.1,
            'accept_credit_cap' => true, 'sources' => [], 'tools' => [], 'notify_email' => false], 'temporal-fixture');
    $run = $store->list('run', $mission['workspace_id'], $mission['id'])[0];
    echo json_encode(['mission_id' => $mission['id'], 'run_id' => $run['id']], JSON_THROW_ON_ERROR) . PHP_EOL; exit(0);
}
if ($action === 'status') {
    $mission = $store->get($argv[2] ?? '');
    echo json_encode(['status' => $mission['status'], 'session_id' => $mission['payload']['session_id'] ?? null,
        'charged_credits' => $mission['payload']['charged_credits'] ?? null], JSON_THROW_ON_ERROR) . PHP_EOL; exit(0);
}
throw new RuntimeException('Specify create or status.');
