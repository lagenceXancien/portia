<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;

/** Stable identity per human action, independent of the other pending approvals. */
final class MissionNotificationRequests
{
    /** Seconds an Agent waits before its owner also gets an e-mail. */
    public const MAIL_AFTER = 1800;
    /** A work this long, in seconds, may end in front of nobody: its end rings the bell. */
    private const LONG = 60;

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
        $ended = self::ended($mission, $status);
        if (!$waiting && !$wanted && !$ended) { return []; }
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
            $requests[$key] = [
                'status' => $status,
                'request_key' => $key,
                'bell' => $waiting || $ended,
                // Nobody asked for an e-mail about an end: the bell says it.
                'mail_after' => $wanted ? 0 : ($waiting ? self::MAIL_AFTER : null),
            ];
        }
        return $requests;
    }

    /** A work someone launched, long enough for them to have left: over since less than an hour. */
    private static function ended(array $mission, string $status): bool
    {
        $payload = $mission['payload'];
        $end = $payload['finished_at'] ?? 0;
        $began = max($mission['created_at'] ?? 0, $payload['attempt_started_at'] ?? 0);

        return in_array($status, ['succeeded', 'failed'], true)
            && in_array($payload['created_by_trigger'] ?? 'manual', ['manual', 'chat'], true)
            && $end - $began >= self::LONG
            && $end > time() - 3600;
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
