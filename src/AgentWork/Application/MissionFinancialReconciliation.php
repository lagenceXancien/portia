<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
/** Reconcile provider totals without restoring erased prompts or sessions. */
final class MissionFinancialReconciliation
{
    public function __construct(private MissionStore $store, private MissionAccess $access,
        #[\Easy\Container\Attributes\Inject(MissionBilling::class)] private MissionBillingInterface $billing) {}
    public function afterCleanup(array $mission, float $providerCredits, string $evidence): array
    {
        if (!is_finite($providerCredits) || $providerCredits < 0 || trim($evidence) === '') { throw new MissionException('cost_evidence_required', 422); }
        return $this->store->transaction(function () use ($mission, $providerCredits, $evidence) {
            $mission = $this->store->get($mission['id']);
            if (($mission['payload']['cleanup_status'] ?? '') !== 'done' || $mission['payload']['charged_credits'] !== null) { throw new MissionException('financial_reconciliation_not_available', 409); }
            $actual = $providerCredits;
            foreach ($mission['payload']['operations'] ?? [] as $operation) {
                if ($operation['status'] === 'rejected') { continue; }
                $cost = $operation['credits'];
                if (!in_array($operation['status'], ['done', 'failed'], true) || !is_numeric($cost) || !is_finite((float) $cost) || $cost < 0) { throw new MissionException('operation_cost_reconciliation_required'); }
                $actual += (float) $cost;
            }
            foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
                if ($operation['status'] === 'rejected') { continue; }
                $cost = $operation['payload']['result']['credits'] ?? null;
                if (!in_array($operation['status'], ['done', 'failed'], true) || !is_numeric($cost) || !is_finite((float) $cost) || $cost < 0) { throw new MissionException('operation_cost_reconciliation_required'); }
                $actual += (float) $cost;
            }
            if (!is_finite($actual)) { throw new MissionException('invalid_usage'); }
            // CAS serializes operator actions; credit settlements retain their own idempotency.
            $mission['payload']['financial_status'] = 'reconciliation'; $mission = $this->store->save($mission);
            $workspace = $this->access->billingWorkspace($mission);
            $mission['payload']['charged_credits'] = $this->billing->settle($workspace, $mission, $actual);
            $mission['payload']['observed_credits'] = $actual;
            $mission['payload']['absorbed_credits'] = max(0, $actual - $mission['payload']['charged_credits'] + (float) ($mission['payload']['refunded_credits'] ?? 0));
            $mission['payload']['financial_status'] = 'settled';
            $mission['payload']['cost_evidence'] = ['reference' => mb_substr(trim($evidence), 0, 1000), 'provider_credits_all_attempts' => $providerCredits, 'recorded_at' => time()];
            if ($mission['status'] === 'reconciliation') { $mission['status'] = $mission['payload']['execution_status'] ?? 'cancelled'; }
            $mission = $this->store->save($mission, 'mission.financial_reconciled');
            if ($mission['kind'] === 'mission') { (new MissionMandates($this->store))->settle($mission); }
            return $mission;
        });
    }
}
