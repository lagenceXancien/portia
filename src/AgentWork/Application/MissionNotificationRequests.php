<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;

/** Stable identity per human action, independent of the other pending approvals. */
final class MissionNotificationRequests
{
    /** Seconds an Agent waits before its owner also gets an e-mail. */
    public const MAIL_AFTER = 1800;

    public static function current(array $mission, iterable $operations): array
    {
        $p = $mission['payload'];
        $status = $p['execution_status'] ?? $mission['status'];
        if (($p['context_revoked'] ?? false) || !in_array($status, ['waiting_user', 'waiting_approval', 'waiting_budget', 'succeeded', 'failed', 'cancelled'], true)) { return []; }
        // A process step's question is a task given to its launcher, told as tasks are: not told twice here.
        if (($p['created_by_trigger'] ?? '') === 'process') { return []; }
        // An Agent that waits for someone always rings the bell; its e-mail waits 30 minutes, and is not
        // sent if the wait ends meanwhile (Yves, 22/11). Asked-for e-mails and unwatched runs keep theirs at once.
        $waiting = str_starts_with($status, 'waiting_');
        $wanted = self::wanted($p, $status);
        if (!$waiting && !$wanted) { return []; }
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
            $requests[$key] = ['status' => $status, 'request_key' => $key, 'mail_after' => $wanted ? 0 : self::MAIL_AFTER];
        }
        return $requests;
    }

    /**
     * An e-mail at once: the person asked for e-mails, or a run nobody watches (a routine) waits
     * for an approval or asks a question (17/11): only its owner can unblock it.
     */
    private static function wanted(array $payload, string $status): bool
    {
        $unattended = ($payload['configuration']['unattended'] ?? false) === true;
        return ($payload['notify_email'] ?? false) === true
            || ($unattended && in_array($status, ['waiting_approval', 'waiting_user'], true));
    }
}
