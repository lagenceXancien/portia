<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\{MissionException, Provider};
/** An evidenced override is bound to one stopped attempt, never reused by its successor. */
final class ProviderCostReconciliation
{
    public static function record(array $mission, float $credits, string $evidence, string $actor): array
    {
        if (!is_finite($credits) || $credits < 0 || trim($evidence) === '' || ($mission['payload']['charged_credits'] ?? null) !== null) { throw new MissionException('cost_evidence_required', 422); }
        if (Provider::mission($mission) === Provider::ANTHROPIC) {
            if (empty($mission['payload']['attempt_id']) || !in_array($mission['payload']['provider_execution_status'] ?? '', ['idle', 'terminated', 'completed', 'canceled', 'failed'], true)
                || ($mission['payload']['error'] ?? '') !== 'usage_pending') { throw new MissionException('stopped_attempt_cost_reconciliation_required', 409); }
            $mission['payload']['provider_cost_reconciliation'] = ['attempt_id' => $mission['payload']['attempt_id'], 'credits' => $credits,
                'evidence' => mb_substr($evidence, 0, 1000), 'actor' => $actor, 'recorded_at' => time()];
        } else { $mission['payload']['native_credits'] = $credits; }
        $mission['payload']['cost_evidence'] = mb_substr($evidence, 0, 1000);
        return $mission;
    }
    public static function quote(array $mission, ?float $measured): ?float
    {
        if ($measured !== null) { return $measured; }
        $record = $mission['payload']['provider_cost_reconciliation'] ?? [];
        return !empty($record['attempt_id']) && $record['attempt_id'] === ($mission['payload']['attempt_id'] ?? null) ? (float) $record['credits'] : null;
    }
}
