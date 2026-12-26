<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
/** A mission owns business operations; attempts only own provider execution. */
final class MissionAttempts
{
    public function __construct(private MissionStore $store) {}
    public function ensure(array $mission): array
    {
        if (!empty($mission['payload']['attempt_id'])) { return $mission; }
        return $this->store->transaction(function () use ($mission) {
            $mission = $this->store->get($mission['id']);
            if (!empty($mission['payload']['attempt_id'])) { return $mission; }
            $attempt = $this->store->create('attempt', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':first',
                ['number' => 1, 'session_id' => $mission['payload']['session_id'] ?? null,
                    'configuration' => $mission['payload']['configuration'], 'sources' => $mission['payload']['sources'],
                    'provider_credits' => null], $mission['id'], $mission['status']);
            $mission['payload']['attempt_id'] = $attempt['id'];
            $mission['payload']['attempt_number'] = 1;
            $mission['payload']['financial_status'] = ($mission['payload']['charged_credits'] ?? null) !== null ? 'settled' : 'reserved';
            $mission['payload']['cleanup_status'] = isset($mission['payload']['provider_deleted_at']) ? 'done' : 'retained';
            return $this->store->save($mission);
        });
    }
    public function snapshot(array $mission): void
    {
        if (empty($mission['payload']['attempt_id'])) { return; }
        $attempt = $this->store->get($mission['payload']['attempt_id'], $mission['workspace_id']);
        $attempt['status'] = $mission['payload']['execution_status'] ?? $mission['status'];
        foreach (['session_id', 'session_creation_started', 'sources', 'current_provider_credits', 'native_credits', 'provider_cost_reconciliation', 'error', 'finished_at'] as $key) {
            if (array_key_exists($key, $mission['payload'])) { $attempt['payload'][$key === 'current_provider_credits' ? 'provider_credits' : $key] = $mission['payload'][$key]; }
        }
        // An attempt that failed before ever starting a provider session spent zero credits.
        if (!isset($attempt['payload']['provider_credits'])
            && empty($attempt['payload']['session_id'])
            && empty($attempt['payload']['session_creation_started'])) {
            $attempt['payload']['provider_credits'] = 0.0;
        }
        $this->store->save($attempt);
    }
    public function previousCost(array $mission): ?float
    {
        $sum = 0.0;
        foreach ($this->store->all('attempt', $mission['workspace_id'], $mission['id']) as $attempt) {
            if ($attempt['id'] === ($mission['payload']['attempt_id'] ?? null)) { continue; }
            if (!isset($attempt['payload']['provider_credits'])) {
                if (empty($attempt['payload']['session_id']) && empty($attempt['payload']['session_creation_started'])) {
                    continue;
                }
                return null;
            }
            $sum += $attempt['payload']['provider_credits'];
        }
        return $sum;
    }
    /** The person speaks again: what the Agent said of the end of its last turn no longer holds. */
    public function goOn(array $mission): array
    {
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            $reported = ($operation['payload']['name'] ?? '') === MissionTools::REPORT_FAILURE;
            if ($reported && empty($operation['payload']['superseded'])) {
                $operation['payload']['superseded'] = true;
                $this->store->save($operation);
            }
        }
        $ending = ['error', 'failure_reason', 'reported_status', 'interrupted'];
        $mission['payload'] = array_diff_key($mission['payload'], array_flip($ending));

        return $mission;
    }
    /**
     * The same attempt goes on in its session, which is still there and remembers everything (t25):
     * a new attempt opens a blank one, and the Agent redid or lost what it had produced (30/09).
     */
    public function reopen(array $mission): array
    {
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if (in_array($operation['status'], ['executing', 'reconciliation'], true)) { throw new MissionException('operation_reconciliation_before_resume'); }
            // An agreement left unanswered when the work stopped is answered « refused » to the session.
            if (!in_array($operation['status'], ['done', 'failed', 'rejected'], true)) { $operation['status'] = 'rejected'; $this->store->save($operation); }
        }
        $mission = $this->goOn($mission);
        $mission['payload']['context_revoked'] = false; $mission['payload']['cancel_requested'] = false;
        $mission['payload']['execution_status'] = 'queued'; $mission['payload']['attempt_started_at'] = time();
        // The pause between the end and the resume is not work: the time allowance starts again.
        $over = ['stop_reason', 'repeated_error', 'stopped_on_repeated_error', 'finished_at', 'waiting_since',
            'waited_seconds', 'generation_wait_since', 'generation_waited_seconds', 'claude_outputs_after',
            'claude_ended_at', 'delivery_reminded', 'review_reminded', 'proofread', 'unreviewed_films', 'final_turn'];
        $mission['payload'] = array_diff_key($mission['payload'], array_flip($over));
        $mission['status'] = 'queued';
        $attempt = $this->store->get($mission['payload']['attempt_id'], $mission['workspace_id']); $attempt['status'] = 'queued'; $this->store->save($attempt);
        return $this->store->save($mission, 'mission.reopened', ['attempt_id' => $attempt['id']]);
    }
    public function begin(array $mission, array $configuration, string $key): array
    {
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if (in_array($operation['status'], ['executing', 'reconciliation'], true)) { throw new MissionException('operation_reconciliation_before_resume'); }
        }
        // Agreements belong to the previous authorized context. Confirmed results
        // survive, but an unexecuted agreement must never cross a reconstruction.
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if (!in_array($operation['status'], ['done', 'failed', 'rejected'], true)) {
                $operation['status'] = 'rejected';
                $operation['payload']['rejection_reason'] = 'attempt_context_replaced';
                $this->store->save($operation);
            }
        }
        $this->snapshot($mission);
        $attempt = $this->store->create('attempt', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $key,
            ['number' => ($mission['payload']['attempt_number'] ?? 1) + 1, 'configuration' => $configuration, 'sources' => $configuration['sources'], 'session_id' => null, 'provider_credits' => null], $mission['id'], 'queued');
        $mission['payload']['attempt_id'] = $attempt['id']; $mission['payload']['attempt_number'] = $attempt['payload']['number'];
        $mission['payload']['configuration'] = $configuration; $mission['payload']['sources'] = $configuration['sources'];
        $mission['payload']['session_id'] = null; $mission['payload']['session_creation_started'] = false;
        unset($mission['payload']['initial_command_id']);
        // A new session: nothing of the one before holds.
        $session = ['continues', 'session_base', 'session_told', 'session_signature', 'session_compacted',
            'session_mode', 'said', 'interrupted', 'final_turn'];
        foreach ($session as $field) {
            unset($mission['payload'][$field]);
        }
        $mission['payload']['context_revoked'] = false; $mission['payload']['cancel_requested'] = false;
        unset($mission['payload']['gateway_suspended'], $mission['payload']['vault_operation_id']);
        $mission['payload']['execution_status'] = 'queued'; $mission['payload']['current_provider_credits'] = null;
        $mission['payload']['attempt_started_at'] = time();
        foreach (['provider_cost_reconciliation', 'provider_execution_status', 'native_credits', 'stop_reason', 'awaiting_turn_after', 'awaiting_since', 'error', 'failure_reason', 'reported_status', 'repeated_error', 'stopped_on_repeated_error', 'provider_deleted_at', 'traces_deleted_at', 'cleanup_status', 'finished_at', 'waiting_since', 'waited_seconds', 'generation_wait_since', 'generation_waited_seconds', 'claude_outputs_after', 'claude_ended_at', 'delivery_reminded', 'worker_outputs_complete', 'provider_usage', 'provider_stop_reason', 'outcome_evaluations'] as $keyToRemove) { unset($mission['payload'][$keyToRemove]); }
        $mission['status'] = 'queued';
        return $this->store->save($mission, 'mission.attempt_created', ['attempt_id' => $attempt['id']]);
    }
}
