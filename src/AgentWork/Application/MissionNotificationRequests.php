<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;

/** Stable identity per human action, independent of the other pending approvals. */
final class MissionNotificationRequests
{
    public static function current(array $mission, iterable $operations): array
    {
        $p = $mission['payload'];
        $status = $p['execution_status'] ?? $mission['status'];
        if (!self::wanted($p, $status) || ($p['context_revoked'] ?? false)) { return []; }
        if (!in_array($status, ['waiting_user', 'waiting_approval', 'waiting_budget', 'succeeded', 'failed', 'cancelled'], true)) { return []; }
        $contexts = [[]];
        if ($status === 'waiting_approval') {
            $contexts = [];
            foreach ($operations as $operation) {
                if ($operation['status'] === 'waiting_approval') { $contexts[] = [$operation['id'], $operation['payload']['fingerprint'] ?? null]; }
            }
        } elseif ($status === 'waiting_user') {
            // Une question posée est exactement le moment où prévenir, et une
            // seule fois par question : son identifiant fait le contexte.
            $questions = [];
            foreach ($operations as $operation) {
                if ($operation['status'] === 'waiting_answer') { $questions[] = [$operation['id']]; }
            }
            $contexts = $questions !== [] ? $questions : [[$p['awaiting_turn_after'] ?? null]];
        }
        elseif ($status === 'waiting_budget') { $contexts = [[$p['credit_cap']]]; }
        $requests = [];
        foreach ($contexts as $context) {
            $key = MissionStore::fingerprint([$mission['id'], $p['attempt_id'] ?? 'first', $status, $context]);
            $requests[$key] = ['status' => $status, 'request_key' => $key];
        }
        return $requests;
    }

    /**
     * The person asked for e-mails, or a run nobody watches (a routine) waits
     * for an approval or asks a question (17/11): only its owner can unblock it,
     * so they always hear of it. A process step's question is a task given to
     * its launcher, told as tasks are: not told twice here.
     */
    private static function wanted(array $payload, string $status): bool
    {
        $unattended = ($payload['configuration']['unattended'] ?? false) === true;
        return ($payload['notify_email'] ?? false) === true
            || ($unattended && $status === 'waiting_approval')
            || ($unattended && $status === 'waiting_user' && ($payload['created_by_trigger'] ?? '') !== 'process');
    }
}
