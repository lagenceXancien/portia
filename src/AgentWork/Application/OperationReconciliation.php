<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
/** Records a verified outcome, without executing the external write again. */
final class OperationReconciliation
{
    public function __construct(private MissionStore $store) {}
    public function record(array $operation, string $outcome, array $result, string $evidence, string $actor, string $key): array
    {
        if ($operation['kind'] !== 'operation' || !in_array($outcome, ['done', 'failed'], true) || trim($evidence) === '' || strlen($evidence) > 1000
            || strlen(MissionStore::json($result)) > 100000 || !is_numeric($result['credits'] ?? null) || !is_finite((float) $result['credits']) || $result['credits'] < 0) {
            throw new MissionException('operation_reconciliation_evidence_required', 422);
        }
        $lease = $this->store->claim($operation['id'], 120);
        if (!$lease) { throw new MissionException('operation_still_running', 409); }
        try {
            return $this->store->transaction(function () use ($operation, $outcome, $result, $evidence, $actor, $key) {
                $op = $this->store->get($operation['id'], $operation['workspace_id']);
                $proof = ['outcome' => $outcome, 'result' => $result, 'evidence' => $evidence];
                $command = $this->store->create('operation_review', $op['workspace_id'], $actor, $op['id'] . ':' . $key,
                    ['fingerprint' => MissionStore::fingerprint($proof)], $op['parent_id']);
                if ($command['payload']['fingerprint'] !== MissionStore::fingerprint($proof)) { throw new MissionException('idempotency_payload_mismatch'); }
                if ($command['status'] === 'done') { return $op; }
                if (!in_array($op['status'], ['executing', 'reconciliation'], true)) { throw new MissionException('operation_already_resolved', 409); }
                $op['payload']['result'] = $result; $op['payload']['reconciliation_evidence'] = trim($evidence);
                $op['status'] = $outcome; $op = $this->store->save($op);
                // Le coût établi remplace l'estimation retenue dans le plafond.
                $this->store->commit((string) $op['parent_id'], (float) $result['credits'] - (float) ($op['payload']['reserved_credits'] ?? 0));
                $command['status'] = 'done'; $this->store->save($command);
                $this->store->appendEvent($op['parent_id'], 'mission.operation_reconciled', ['operation_id' => $op['id']]);
                return $op;
            });
        } finally { $this->store->release($operation['id'], $lease); }
    }
}
