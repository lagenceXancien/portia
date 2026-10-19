<?php
declare(strict_types=1);
/** Real competing database transactions; supplier amounts are deliberately synthetic. */
function verifyMissionSettlementRaces(\Psr\Container\ContainerInterface $container): array
{
    if (getenv('ENVIRONMENT') !== 'test' || getenv('AVATAWORK_E2E_RELEASE_AUTHENTICATED') !== '1') { throw new RuntimeException('isolated_harness_only'); }
    $em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
    $store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
    $billing = $container->get(\AgentWork\Application\MissionBilling::class); $results = [];
    foreach (['settle15', 'release'] as $competitor) {
        $user = new \User\Domain\Entities\UserEntity(new \User\Domain\ValueObjects\Email('settlement-' . bin2hex(random_bytes(8)) . '@example.test'), new \User\Domain\ValueObjects\FirstName('Settlement'), new \User\Domain\ValueObjects\LastName('Race'));
        $workspace = $user->getCurrentWorkspace(); $workspace->setCreditCount(new \Billing\Domain\ValueObjects\CreditCount(100));
        $em->persist($user); $em->flush();
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'race', ['credit_cap' => 30, 'charged_credits' => null]);
        $id = $billing->reserve($workspace, $mission, 'initial', 30);
        $mission['payload']['reservations'] = [['id' => $id, 'amount' => 30]]; $mission = $store->save($mission);
        $barrier = getenv('AVATAWORK_E2E_RUNTIME_ROOT') . '/settlement-' . $competitor; $processes = [];
        try {
            foreach (['settle20', $competitor] as $index => $action) {
                $runtime = $barrier . '-worker-' . $index; mkdir($runtime, 0700, true);
                $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'zend.exception_ignore_args=1', __DIR__ . '/qa-mission-settlement-worker.php', $mission['id'], $barrier, (string) $index, $action], dirname(__DIR__), ['AVATAWORK_E2E_RUNTIME_ROOT' => $runtime]);
                $process->setTimeout(90); $process->start(); $processes[] = $process;
            }
            $deadline = microtime(true) + 60;
            while (!is_file($barrier . '.0') || !is_file($barrier . '.1')) {
                foreach ($processes as $process) { if (!$process->isRunning()) { throw new RuntimeException($process->getErrorOutput()); } }
                if (microtime(true) > $deadline) { throw new RuntimeException('settlement_barrier_timeout'); } usleep(10000);
            }
            file_put_contents($barrier, 'start');
            foreach ($processes as $process) { $process->wait(); if (!$process->isSuccessful()) { throw new RuntimeException($process->getErrorOutput()); } }
            $db = $em->getConnection();
            $reservation = $db->fetchAssociative('SELECT status, actual_credit_count FROM credit_reservation WHERE id = ?', [\Ramsey\Uuid\Uuid::fromString($id)->getBytes()], [\Doctrine\DBAL\ParameterType::BINARY]);
            $wallet = $db->fetchAssociative('SELECT credit_count, allocated_credit_count FROM workspace WHERE id = ?', [$workspace->getId()->getValue()->getBytes()], [\Doctrine\DBAL\ParameterType::BINARY]);
            $paid = $reservation['status'] === 'settled' ? (float) $reservation['actual_credit_count'] : 0.0;
            $allowed = $competitor === 'release' ? [0.0, 20.0] : [15.0, 20.0];
            if (!in_array($reservation['status'], ['settled', 'released'], true) || !in_array($paid, $allowed, true)
                || (float) $wallet['credit_count'] !== 100 - $paid || (float) $wallet['allocated_credit_count'] !== 0.0
                || $billing->settle($workspace, $mission, 30) !== $paid) { throw new RuntimeException('settlement_race_invariant_failed'); }
            $results[$competitor] = ['status' => $reservation['status'], 'charged' => $paid, 'balance' => (float) $wallet['credit_count'], 'allocated' => 0];
        } finally { foreach ($processes as $process) { if ($process->isRunning()) { $process->stop(); } } }
    }
    return $results;
}
