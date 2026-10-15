<?php
declare(strict_types=1);

/** Exercises actual ORM persistence and Billing services in the disposable harness database. */
function verifyMissionCredits(\Psr\Container\ContainerInterface $container): int
{
    if (getenv('ENVIRONMENT') !== 'test' || getenv('AVATAWORK_E2E_RELEASE_AUTHENTICATED') !== '1') {
        throw new RuntimeException('Mission credit checks require the isolated authenticated harness.');
    }
    $em = $container->get(\Doctrine\ORM\EntityManagerInterface::class);
    $store = $container->get(\AgentWork\Infrastructure\Persistence\MissionStore::class);
    $billing = $container->get(\AgentWork\Application\MissionBilling::class);
    $corrections = $container->get(\AgentWork\Application\MissionCreditCorrections::class);
    $user = new \User\Domain\Entities\UserEntity(new \User\Domain\ValueObjects\Email('credits-' . bin2hex(random_bytes(8)) . '@example.test'), new \User\Domain\ValueObjects\FirstName('Credits'), new \User\Domain\ValueObjects\LastName('Validation'));
    $workspace = $user->getCurrentWorkspace();
    $workspace->setCreditCount(new \Billing\Domain\ValueObjects\CreditCount(100));
    $em->persist($user); $em->flush();
    $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'financial-check', ['credit_cap' => 30, 'charged_credits' => null]);
    $longKey = 'resume:' . str_repeat('k', 128);
    $reservation = $billing->reserve($workspace, $mission, $longKey, 30);
    if ($billing->reserve($workspace, $mission, $longKey, 30) !== $reservation) { throw new RuntimeException('Long correlation replay created another reservation.'); }
    $correlation = $em->getConnection()->fetchOne('SELECT correlation_id FROM credit_reservation WHERE id = ?', [\Ramsey\Uuid\Uuid::fromString($reservation)->getBytes()], [\Doctrine\DBAL\ParameterType::BINARY]);
    if ($correlation !== $mission['id'] . ':' . $longKey) { throw new RuntimeException('Continuation correlation must not be truncated.'); }
    $mission['payload']['reservations'] = [['id' => $reservation, 'amount' => 30]];
    $mission['payload']['charged_credits'] = $billing->settle($workspace, $mission, 20);
    $mission['status'] = 'succeeded'; $mission = $store->save($mission);
    $checks = 0;
    $balance = static function (float $expected) use ($em, $workspace, &$checks): void {
        $persisted = $em->getConnection()->fetchOne('SELECT credit_count FROM workspace WHERE id = ?', [$workspace->getId()->getValue()->getBytes()], [\Doctrine\DBAL\ParameterType::BINARY]);
        if ($persisted === false || abs((float) $persisted - $expected) > 0.000001) {
            throw new RuntimeException('Persisted mission credit balance mismatch.');
        }
        ++$checks;
    };
    $balance(80);
    $container->get(\AgentWork\Application\MissionAccess::class)->identities($mission, false);
    // The wallet committed, but a caller may have lost the acknowledgement.
    // A later supplier amount must not rewrite that confirmed customer debit.
    if ($billing->settle($workspace, $mission, 27) !== 20.0) {
        throw new RuntimeException('Settlement replay must return the historical debit, not the new supplier cost.');
    }
    $balance(80);
    $overage = $corrections->record($mission, ['corrected_provider_credits' => 27, 'evidence' => 'simulated:overage'], (string) $user->getId(), 'overage');
    $balance(80);
    $input = ['corrected_provider_credits' => 12, 'evidence' => 'simulated:overcharge', 'previous_correction_id' => $overage['id'], 'confirm_overcharge' => true];
    $refund = $corrections->record($mission, $input, (string) $user->getId(), 'refund');
    $balance(88);
    $corrections->record($mission, $input, (string) $user->getId(), 'refund');
    $balance(88);
    $archive = (new \AgentWork\Application\MissionAccountingArchive($store))->preserve($store->get($mission['id']));
    $corrections->record($archive, ['corrected_provider_credits' => 0, 'evidence' => 'simulated:archive', 'previous_correction_id' => $refund['id'], 'confirm_overcharge' => true], 'accounting-operator', 'archive');
    $balance(100);
    $continuation = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'expired-check', ['credit_cap' => 40, 'charged_credits' => null]);
    $old = $billing->reserve($workspace, $continuation, 'expired', 20);
    $fresh = $billing->reserve($workspace, $continuation, 'fresh', 20);
    $em->getConnection()->executeStatement('UPDATE credit_reservation SET expires_at = ? WHERE id = ?', ['2000-01-01 00:00:00', \Ramsey\Uuid\Uuid::fromString($old)->getBytes()], [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::BINARY]);
    $continuation['payload']['reservations'] = [['id' => $old, 'amount' => 20], ['id' => $fresh, 'amount' => 20], ['id' => $fresh, 'amount' => 20]];
    if ($billing->settle($workspace, $continuation, 15) !== 15.0) { throw new RuntimeException('Expired hold must not consume the amount payable from a valid hold.'); }
    $balance(85);
    if ($billing->settle($workspace, $continuation, 30) !== 15.0) { throw new RuntimeException('Duplicate references and replay must preserve the debit.'); }
    $balance(85);
    // Exercise successive consent versions against the actual wallet, not a mock ledger.
    $mandates = $container->get(\AgentWork\Application\MissionMandates::class);
    $workspaceId = (string) $workspace->getId(); $ownerId = (string) $user->getId();
    $definition = ['model' => 'financial-harness', 'credit_cap' => 30, 'sources' => [], 'tools' => []];
    $consent = ['accepted' => true, 'per_mission_cap' => 30, 'total_cap' => 30, 'expires_at' => time() + 3600, 'mission' => $definition];
    $mandate = $mandates->create($workspaceId, $ownerId, $consent, 'successive-first');
    $durable = $mandates->admit($mandate['id'], $workspaceId, $ownerId, $definition, 'launch', function () use ($store, $billing, $workspace, $workspaceId, $ownerId) {
        $row = $store->create('mission', $workspaceId, $ownerId, 'successive-mandates', ['credit_cap' => 30, 'charged_credits' => null]);
        $row['payload']['reservations'] = [['id' => $billing->reserve($workspace, $row, 'first', 30), 'amount' => 30]];
        return $store->save($row);
    });
    $expectedCharges = [10.0, 8.0, 6.0]; $mandateIds = [$mandate['id']];
    foreach ([10.0, 18.0, 24.0] as $index => $cumulative) {
        if ($index > 0) {
            $mandate = $mandates->renew($mandate['id'], $workspaceId, $ownerId, $consent, 'successive-renew-' . $index);
            $mandateIds[] = $mandate['id'];
            $durable = $store->transaction(function () use ($mandates, $billing, $store, $workspace, $durable, $definition, $mandate, $index) {
                $mandates->continueMission($durable, $definition, $mandate['id'], 'continue-' . $index);
                // Lost acknowledgement: repeat admission before changing the execution state.
                $mandates->continueMission($durable, $definition, $mandate['id'], 'continue-' . $index);
                $base = (float) $durable['payload']['charged_credits'];
                $durable['payload']['charged_base'] = $base;
                $durable['payload']['settled_reservations'] = array_merge($durable['payload']['settled_reservations'] ?? [], $durable['payload']['reservations']);
                $durable['payload']['charged_credits'] = null;
                $durable['payload']['reservations'] = [['id' => $billing->reserve($workspace, $durable, 'continue-' . $index, 30 - $base), 'amount' => 30 - $base]];
                return $store->save($durable);
            });
        }
        $durable['payload']['charged_credits'] = $billing->settle($workspace, $durable, $cumulative);
        $durable = $store->save($durable);
        $mandates->settle($durable); $mandates->settle($durable);
        if ($billing->settle($workspace, $durable, 30) !== $cumulative) { throw new RuntimeException('Continuation settlement replay changed cumulative debit.'); }
        $balance(85 - $cumulative);
        $uses = iterator_to_array($store->all('mandate_use', $workspaceId, $durable['id']), false);
        if (count($uses) !== $index + 1) { throw new RuntimeException('Continuation consent was engaged more than once.'); }
        foreach ($mandateIds as $position => $mandateId) {
            $persisted = $store->get($mandateId, $workspaceId);
            $matching = array_values(array_filter($uses, static fn (array $use): bool => $use['payload']['mandate_id'] === $mandateId));
            if (count($matching) !== 1 || $matching[0]['status'] !== 'settled'
                || (float) $matching[0]['payload']['charged'] !== $expectedCharges[$position]
                || (float) $persisted['payload']['committed'] !== $expectedCharges[$position]) {
                throw new RuntimeException('Historical mandate attribution changed after continuation.');
            }
        }
    }
    // A renewed mandate grants consent, not money: wallet refusal must roll back its engagement.
    $pressure = $store->create('mission', $workspaceId, $ownerId, 'wallet-pressure', ['credit_cap' => 60, 'charged_credits' => null]);
    $pressure['payload']['reservations'] = [['id' => $billing->reserve($workspace, $pressure, 'pressure', 60), 'amount' => 60]];
    $billing->settle($workspace, $pressure, 60);
    $renewed = $mandates->renew($mandate['id'], $workspaceId, $ownerId, $consent, 'wallet-refusal-renewal');
    $refused = false;
    try {
        $store->transaction(function () use ($mandates, $billing, $workspace, $durable, $definition, $renewed) {
            $mandates->continueMission($durable, $definition, $renewed['id'], 'wallet-refusal');
            $billing->reserve($workspace, $durable, 'wallet-refusal', 6);
        });
    } catch (\Ai\Domain\Exceptions\InsufficientCreditsException $error) { $refused = true; }
    if (!$refused || (float) $store->get($renewed['id'], $workspaceId)['payload']['committed'] !== 0.0
        || count(iterator_to_array($store->all('mandate_use', $workspaceId, $durable['id']), false)) !== 3
        || (float) $store->get($durable['id'], $workspaceId)['payload']['charged_credits'] !== 24.0) {
        throw new RuntimeException('Wallet refusal must not leave a mandate engagement or reset cumulative charges.');
    }
    $balance(1);

    // A late correction must remain possible from the owner-free accounting
    // archive after the AgentWork part of an initiator erasure. It must neither
    // recreate a mission/user dependency nor change the historical settlement.
    $erasedUser = new \User\Domain\Entities\UserEntity(new \User\Domain\ValueObjects\Email('erased-finance-' . bin2hex(random_bytes(8)) . '@example.test'), new \User\Domain\ValueObjects\FirstName('Erased'), new \User\Domain\ValueObjects\LastName('Finance'));
    $erasedWorkspace = $erasedUser->getCurrentWorkspace();
    $erasedWorkspace->setCreditCount(new \Billing\Domain\ValueObjects\CreditCount(20));
    $em->persist($erasedUser); $em->flush();
    $erasedMission = $store->create('mission', (string) $erasedWorkspace->getId(), (string) $erasedUser->getId(), 'erasure-finance', [
        'credit_cap' => 10, 'charged_credits' => null, 'reservations' => [],
        'configuration' => ['model' => 'financial-harness', 'instructions' => '', 'sources' => [], 'tools' => [], 'connections' => []],
        'sources' => [], 'collaborators' => [], 'session_id' => null,
    ]);
    $erasedReservation = $billing->reserve($erasedWorkspace, $erasedMission, 'initial', 10);
    $erasedMission['payload']['reservations'] = [['id' => $erasedReservation, 'amount' => 10]];
    $erasedMission['payload']['charged_credits'] = $billing->settle($erasedWorkspace, $erasedMission, 8);
    $erasedMission['status'] = 'succeeded'; $erasedMission = $store->save($erasedMission);
    $erasedWorkspaceId = (string) $erasedWorkspace->getId(); $erasedOwnerId = (string) $erasedUser->getId();
    $erasedBalance = static function (float $expected) use ($em, $erasedWorkspace): void {
        $value = $em->getConnection()->fetchOne('SELECT credit_count FROM workspace WHERE id = ?', [$erasedWorkspace->getId()->getValue()->getBytes()], [\Doctrine\DBAL\ParameterType::BINARY]);
        if ($value === false || abs((float) $value - $expected) > 0.000001) { throw new RuntimeException('Erased mission accounting balance mismatch.'); }
    };
    $erasedBalance(12);
    $neverRemote = new \Symfony\Component\HttpClient\MockHttpClient(static function (): void { throw new RuntimeException('Erasure without a provider session must not call the provider.'); });
    $adapter = new \AgentWork\Infrastructure\Privacy\AgentsPrivacyErasureAdapter($store, new \AgentWork\Infrastructure\OpenAi\AgentsClient($neverRemote, 'test-only'), $em->getConnection());
    $adapter->erase($erasedOwnerId); $adapter->erase($erasedOwnerId);
    if ($store->owned($erasedOwnerId) !== [] || $store->affectedMissions('user', $erasedOwnerId) !== []) { throw new RuntimeException('Erasure left an AgentWork identity dependency.'); }
    $archives = $store->list('accounting', $erasedWorkspaceId);
    if (count($archives) !== 1 || (float) $archives[0]['payload']['charged_credits'] !== 8.0) { throw new RuntimeException('Erasure did not preserve the historical customer settlement.'); }
    $late = $corrections->record($archives[0], ['corrected_provider_credits' => 5, 'evidence' => 'simulated:post-erasure', 'confirm_overcharge' => true], 'accounting-operator', 'post-erasure');
    $corrections->record($archives[0], ['corrected_provider_credits' => 5, 'evidence' => 'simulated:post-erasure', 'confirm_overcharge' => true], 'accounting-operator', 'post-erasure');
    $erasedBalance(15);
    if ((float) $late['payload']['refunded_credits'] !== 3.0 || $late['payload']['mission_reference'] !== $erasedMission['id']) { throw new RuntimeException('Post-erasure correction lost its minimal accounting attribution.'); }

    return $checks;
}
