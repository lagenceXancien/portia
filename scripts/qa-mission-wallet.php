<?php
declare(strict_types=1);
function verifyConcurrentMissionWallet(\Psr\Container\ContainerInterface $container): array
{
    $em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
    $store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
    $user = new \User\Domain\Entities\UserEntity(new \User\Domain\ValueObjects\Email('wallet-concurrency@example.test'), new \User\Domain\ValueObjects\FirstName('Wallet'), new \User\Domain\ValueObjects\LastName('Test'));
    $workspace = $user->getCurrentWorkspace(); $workspace->setCreditCount(new \Billing\Domain\ValueObjects\CreditCount(5));
    $em->persist($user); $em->flush(); $processes = [];
    $runtime = getenv('AVATAWORK_E2E_RUNTIME_ROOT'); $barrier = $runtime . '/wallet-go';
    try {
        foreach (['first', 'second'] as $key) {
            $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), $key, ['credit_cap' => 5]);
            $workerRoot = $runtime . '/wallet-worker-' . $key; mkdir($workerRoot, 0700, true);
            $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'zend.exception_ignore_args=1', __DIR__ . '/qa-mission-wallet-worker.php', $mission['id'], $barrier, $key], dirname(__DIR__), ['AVATAWORK_E2E_RUNTIME_ROOT' => $workerRoot]);
            $process->setTimeout(60); $process->start(); $processes[] = $process;
        }
        $deadline = microtime(true) + 40;
        while (!is_file($barrier . '.first') || !is_file($barrier . '.second')) {
            foreach ($processes as $process) { if (!$process->isRunning()) { throw new RuntimeException($process->getErrorOutput() . $process->getOutput()); } }
            if (microtime(true) > $deadline) { throw new RuntimeException('wallet_barrier_timeout'); }
            usleep(10000);
        }
        file_put_contents($barrier, 'start'); $outcomes = [];
        foreach ($processes as $process) { $process->wait(); if (!$process->isSuccessful()) { throw new RuntimeException($process->getErrorOutput()); } $outcomes[] = $process->getOutput(); }
        sort($outcomes);
        $db = $em->getConnection(); $id = $workspace->getId()->getValue()->getBytes();
        $allocated = $db->fetchOne('SELECT allocated_credit_count FROM workspace WHERE id = ?', [$id], [\Doctrine\DBAL\ParameterType::BINARY]);
        $count = $db->fetchOne('SELECT COUNT(*) FROM credit_reservation WHERE workspace_id = ?', [$id], [\Doctrine\DBAL\ParameterType::BINARY]);
        if ($outcomes !== ['budget_blocked', 'reserved'] || (float) $allocated !== 5.0 || (int) $count !== 1) { throw new RuntimeException('shared_wallet_overcommitted'); }
        return ['outcomes' => $outcomes, 'allocated' => (float) $allocated, 'reservations' => (int) $count];
    } finally { foreach ($processes as $process) { if ($process->isRunning()) { $process->stop(); } } }
}
