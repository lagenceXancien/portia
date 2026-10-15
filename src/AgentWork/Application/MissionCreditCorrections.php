<?php
declare(strict_types=1);
namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\{LockMode, ParameterType};
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/** Append-only correction evidence; the settled customer charge is never rewritten. */
final class MissionCreditCorrections
{
    public function __construct(private MissionStore $store, private MissionAccess $access, private EntityManagerInterface $em, private BillingService $billing) {}

    public function record(array $mission, array $input, string $actor, string $key): array
    {
        $cost = $input['corrected_provider_credits'] ?? null;
        $evidence = trim((string) ($input['evidence'] ?? ''));
        if (!is_numeric($cost) || !is_finite((float) $cost) || $cost < 0 || $evidence === '' || strlen($evidence) > 4000) {
            throw new MissionException('correction_evidence_required', 422);
        }
        return $this->store->transaction(function () use ($mission, $input, $actor, $key, $cost, $evidence) {
            $mission = $this->store->get($mission['id'], $mission['workspace_id']);
            $workspace = $this->access->billingWorkspace($mission);
            $attribution = $this->attribution($mission, $input);
            $fingerprint = MissionStore::fingerprint($input);
            $dedup = $mission['id'] . ':' . $actor . ':' . $key;
            $previous = $this->store->byKey('credit_correction', $mission['workspace_id'], $dedup);
            if ($previous) {
                if ($previous['payload']['fingerprint'] !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
                return $previous;
            }
            $p = $mission['payload'];
            if (!empty($p['accounting_expired_at'])) { throw new MissionException('accounting_retention_expired'); }
            if (!in_array($mission['kind'], ['mission', 'accounting'], true) || ($p['charged_credits'] ?? null) === null) {
                throw new MissionException('final_settlement_required');
            }
            if (($input['previous_correction_id'] ?? null) !== ($p['last_correction_id'] ?? null)) {
                throw new MissionException('correction_review_stale');
            }
            // CAS serializes corrections with continuation, cancellation and budget changes.
            $mission = $this->store->save($mission);
            $this->em->lock($workspace, LockMode::PESSIMISTIC_WRITE);
            // Refreshing an entity mutates readonly embedded values. Read the current
            // balance under its row lock and replace the value object instead.
            $connection = $this->em->getConnection();
            $lock = $connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform ? '' : ' FOR UPDATE';
            $balance = $connection->fetchAssociative('SELECT credit_count FROM workspace WHERE id = ?' . $lock,
                [$workspace->getId()->getValue()->getBytes()], [ParameterType::BINARY]);
            if ($balance === false) { throw new MissionException('mission_resource_not_found', 404); }
            $workspace->setCreditCount(new CreditCount($balance['credit_count'] === null ? null : (float) $balance['credit_count']));
            $debited = 0.0; $seen = [];
            foreach ([...($p['settled_reservations'] ?? []), ...($p['reservations'] ?? [])] as $entry) {
                if (isset($seen[$entry['id']])) { continue; }
                $seen[$entry['id']] = true;
                $row = $this->em->getConnection()->fetchAssociative(
                    'SELECT status, actual_credit_count, estimated_credit_count, model FROM credit_reservation WHERE id = ? AND workspace_id = ?',
                    [Uuid::fromString($entry['id'])->getBytes(), $workspace->getId()->getValue()->getBytes()],
                    [ParameterType::BINARY, ParameterType::BINARY]
                );
                if (!$row || !in_array($row['status'], ['settled', 'released', 'expired'], true)) { throw new MissionException('reservation_requires_reconciliation'); }
                if ($row['status'] === 'settled' && (float) $row['estimated_credit_count'] > 0 && $row['model'] === MissionBilling::LEDGER_MODEL) {
                    $debited += (float) $row['actual_credit_count'];
                }
            }
            if ($debited + 0.000000001 < (float) $p['charged_credits']) { throw new MissionException('settlement_evidence_mismatch'); }
            $alreadyReturned = (float) ($p['refunded_credits'] ?? 0);
            $net = max(0, (float) $p['charged_credits'] - $alreadyReturned);
            $refund = max(0, $net - (float) $cost);
            if ($refund > 0 && ($input['confirm_overcharge'] ?? false) !== true) { throw new MissionException('overcharge_confirmation_required', 422); }
            $journal = $this->store->create('credit_correction', $mission['workspace_id'], $actor, $dedup, [
                'fingerprint' => $fingerprint, 'evidence' => $evidence,
                'actor_reference' => hash('sha256', $actor),
                'mission_reference' => $p['mission_reference'] ?? $mission['id'],
                'previous_correction_id' => $p['last_correction_id'] ?? null,
                'attribution' => $attribution,
                'settled_customer_credits' => (float) $p['charged_credits'],
                'corrected_provider_credits' => (float) $cost,
                'refunded_credits' => $refund, 'total_refunded_credits' => $alreadyReturned + $refund,
                'absorbed_credits' => max(0, (float) $cost - ($net - $refund)),
            ], $mission['id'], 'done');
            if ($refund > 0) { $this->billing->restoreVerifiedCredits($workspace, new CreditCount($refund)); $this->em->flush(); }
            $mission['payload']['refunded_credits'] = $alreadyReturned + $refund;
            $mission['payload']['corrected_provider_credits'] = (float) $cost;
            $mission['payload']['absorbed_credits'] = $journal['payload']['absorbed_credits'];
            $mission['payload']['last_correction_id'] = $journal['id'];
            $this->store->save($mission);
            return $journal;
        });
    }

    /** References explain a total correction; they never authorize another wallet. */
    private function attribution(array $mission, array $input): array
    {
        $result = [];
        foreach (['attempt_id' => 'attempt', 'operation_id' => 'operation'] as $field => $kind) {
            if (empty($input[$field])) { continue; }
            $id = (string) $input[$field];
            if ($mission['kind'] === 'accounting') {
                $matches = array_values(array_filter($mission['payload'][$kind === 'attempt' ? 'attempts' : 'operations'] ?? [], fn ($row) => $row['id'] === $id));
                if (count($matches) !== 1) { throw new MissionException('correction_reference_unavailable', 422); }
                $payload = $matches[0];
            } else {
                $row = $this->store->get($id, $mission['workspace_id']);
                if ($row['kind'] !== $kind || $row['parent_id'] !== $mission['id']) { throw new MissionException('correction_reference_unavailable', 422); }
                $payload = $row['payload'];
            }
            if ($kind === 'operation' && isset($result['attempt_id']) && ($payload['attempt_id'] ?? null) !== $result['attempt_id']) { throw new MissionException('correction_reference_mismatch', 422); }
            $result[$field] = $id;
        }
        return $result;
    }
}
