<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;
/** Owner-free billing references survive content erasure; no source or provider transcript is copied. */
final class MissionAccountingArchive
{
    public const OWNER = '00000000-0000-0000-0000-000000000000';
    public function __construct(private MissionStore $store) {}
    public function preserve(array $mission): ?array
    {
        if (empty($mission['payload']['reservations']) && empty($mission['payload']['settled_reservations'])) { return null; }
        $payload = array_intersect_key($mission['payload'], array_flip(['credit_cap', 'charged_base', 'charged_credits', 'observed_credits', 'financial_status', 'reservations', 'settled_reservations', 'refunded_credits', 'corrected_provider_credits', 'absorbed_credits', 'last_correction_id']));
        $payload['charged_credits'] ??= null;
        $payload['cleanup_status'] = 'done'; $payload['execution_status'] = 'cancelled';
        $payload['accounting_retention'] = ['version' => $mission['payload']['retention']['version'] ?? null,
            'rule' => $mission['payload']['retention']['categories']['accounting'] ?? [],
            'anchor' => $mission['payload']['finished_at'] ?? $mission['created_at']];
        $payload['privacy_subject_digests'] = $mission['payload']['privacy_subject_digests'] ?? [];
        $payload['mission_reference'] = $mission['id']; $payload['operations'] = []; $payload['attempts'] = [];
        foreach ($this->store->all('attempt', $mission['workspace_id'], $mission['id']) as $attempt) {
            $payload['attempts'][] = ['id' => $attempt['id'], 'number' => $attempt['payload']['number'] ?? null];
        }
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $op) {
            $payload['operations'][] = ['id' => $op['id'], 'status' => $op['status'], 'credits' => $op['payload']['result']['credits'] ?? null] + (isset($op['payload']['attempt_id']) ? ['attempt_id' => $op['payload']['attempt_id']] : []);
        }
        $archive = $this->store->create('accounting', $mission['workspace_id'], self::OWNER, $mission['id'], $payload, status: ($payload['charged_credits'] === null ? 'reconciliation' : 'settled'));
        $this->store->archiveCorrections($mission, $archive);
        self::scheduleExpiry($this->store, $archive);
        return $archive;
    }

    public static function scheduleExpiry(MissionStore $store, array $archive): void
    {
        $store->transaction(function () use ($store, $archive): void {
            $job = $store->create('accounting_retention', $archive['workspace_id'], self::OWNER, $archive['id'], [], $archive['id']);
            if ($job['revision'] !== 1) { return; }
            $policy = $archive['payload']['accounting_retention'] ?? [];
            $days = $policy['rule']['days'] ?? null;
            if (!is_int($days) || $days < 0 || empty($policy['version']) || !is_int($policy['anchor'] ?? null)) {
                $job['status'] = 'blocked'; $job['payload']['error'] = 'retention_policy_required:accounting';
            } else { $job['next_at'] = $policy['anchor'] + $days * 86400; }
            $store->save($job);
        });
    }
}
