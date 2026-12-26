<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Anthropic;

use AgentWork\Application\MissionService;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;

/**
 * One conversation, one session: the next request goes on in the session the last one left, which remembers
 * everything, instead of opening a blank one that hears a summary of it.
 */
final class SessionContinuation
{
    /** A session keeps its sandbox thirty days from its opening; a day is left for the work to come. */
    private const MAX_AGE = 29 * 86400;

    /**
     * The engine keeps what it has read for five minutes, then reads the whole conversation again at full price: above
     * this many tokens (half a dollar for one short message), the Agent starts again from what was said and from the
     * documents it handed over.
     */
    private const HEAVY = 100000;
    private const REMEMBERED = 300;

    /** How long a request waits for the work the person has just stopped to let go of its session, in seconds. */
    private const STOPPING = 60;

    /** Whatever ended or emptied the work before: its session is not to be trusted, or no longer there. */
    private const CLOSED = ['context_revoked', 'delete_requested', 'privacy_review_required', 'provider_deleted_at',
        'traces_deleted_at', 'technical_restart_required'];

    public function __construct(
        private MissionStore $store,
        private ManagedAgentsClient $client,
        private SessionConfiguration $configuration,
    ) {
    }

    /** « Stop », then something else: the session, and all it remembers, is free in a few seconds. */
    public function isNear(array $mission): bool
    {
        $previous = $this->followed($mission);

        return $previous !== null && !empty($previous['payload']['cancel_requested'])
            && in_array($previous['status'], MissionService::LIVE, true)
            && time() - $mission['created_at'] < self::STOPPING;
    }

    /** The work, in the session of the one it follows; null when it has to open its own. */
    public function adopt(array $mission): ?array
    {
        $previous = $this->previous($mission);
        $session = $previous === null ? null : $this->store->sessionOf($previous);
        // Another request of the conversation went on in it first.
        if ($session === null || $session['parent_id'] !== $previous['id']) {
            return null;
        }
        $signature = $this->configuration->signature($mission);
        if ($signature === null || $signature !== ($previous['payload']['session_signature'] ?? null)) {
            return null;
        }
        $base = $this->base($previous);
        if ($base === null) {
            return null;
        }
        $mission['status'] = 'running';
        $mission['payload'] = array_replace($mission['payload'], [
            'session_id' => $previous['payload']['session_id'],
            'session_base' => $base,
            'session_signature' => $signature,
            'session_told' => $previous['payload']['session_told'] ?? [],
            'attempt_started_at' => time(),
        ]);

        return $this->store->transaction(fn (): ?array => $this->store->handOver($session, $mission['id'])
            ? $this->store->save($mission, 'mission.session_created', ['continued' => true]) : null);
    }

    /**
     * Gives the session what this work brings: its actions, its budget, its documents. If the engine refuses, the work
     * comes back without a session and opens its own.
     */
    public function prepare(array $mission): array
    {
        $refused = false;
        $threads = [];
        try {
            $this->configuration->update($mission);
            $threads = $this->dismissTeam($mission);
        } catch (MissionException $error) {
            if (!in_array($error->reason, ['anthropic_http_400', 'anthropic_http_404'], true)) {
                throw $error;
            }
            $refused = true;
        }
        $mission = $this->store->get($mission['id']);
        $mission['payload']['session_base']['prepared'] = true;
        $mission['payload']['session_base']['threads'] = $threads;
        if ($refused) {
            $mission['payload']['session_id'] = null;
            foreach (['continues', 'session_base', 'session_told', 'session_signature'] as $field) {
                unset($mission['payload'][$field]);
            }
        }

        return $this->store->save($mission);
    }

    private function followed(array $mission): ?array
    {
        if (empty($mission['payload']['continues'])) {
            return null;
        }
        try {
            return $this->store->get($mission['payload']['continues'], $mission['workspace_id']);
        } catch (MissionException) {
            return null;
        }
    }

    /** The work this one follows, when nothing forbids going on from it. */
    private function previous(array $mission): ?array
    {
        $previous = $this->followed($mission);
        if ($previous === null) {
            return null;
        }
        $now = $mission['payload'];
        $then = $previous['payload'];
        $over = in_array($previous['status'], ['succeeded', 'failed', 'cancelled'], true)
            && !empty($then['session_id'])
            // A conversation that still holds a refused turn is refused again.
            && ($then['error'] ?? '') !== 'model_refused'
            && (($then['context_tokens'] ?? 0) <= self::HEAVY
                || $mission['created_at'] - ($then['finished_at'] ?? 0) < self::REMEMBERED)
            && array_filter(array_intersect_key($then, array_flip(self::CLOSED))) === [];
        // The session knows every document of the works before: whoever reads this one must be allowed them all, which
        // is checked on its own list at each pass (MissionAccess::audience).
        $lost = array_diff(
            array_map(MissionStore::json(...), $then['sources'] ?? []),
            array_map(MissionStore::json(...), $now['sources'] ?? []),
        );

        return $over && $lost === [] && self::circle($previous) === self::circle($mission) ? $previous : null;
    }

    /** Who a session answers, where, and as which Agent: it never leaves that circle. */
    private static function circle(array $mission): array
    {
        $payload = $mission['payload'];
        $collaborators = $payload['collaborators'] ?? [];
        sort($collaborators);
        // A project's editors answer its Agents (MissionAccess::projectEditor).
        $isProject = static fn (array $source): bool => ($source['type'] ?? '') === 'work_folder';
        $projects = array_column(array_filter($payload['sources'] ?? [], $isProject), 'id');
        sort($projects);

        return [$mission['owner_id'], $collaborators, $projects, $payload['conversation_id'] ?? null,
            $payload['configuration']['agent_definition_id'] ?? null];
    }

    /** Where the session stood when the work took it over; null when it cannot go on. */
    private function base(array $previous): ?array
    {
        $payload = $previous['payload'];
        $path = '/sessions/' . ManagedAgentsClient::id($payload['session_id']);
        try {
            $session = $this->client->request('GET', $path);
            $idle = EventHistory::lastStop($this->client, $payload['session_id']);
            $files = iterator_to_array($this->client->pages('/files', ['scope_id' => $payload['session_id']]), false);
        } catch (MissionException $error) {
            if ($error->reason !== 'anthropic_http_404') {
                throw $error;
            }

            return null;
        }
        if (
            ($session['status'] ?? '') !== 'idle'
            || (int) strtotime((string) ($session['created_at'] ?? '')) < time() - self::MAX_AGE
            || !isset($session['usage']['list_cost']['amount'])
            || (EventHistory::stopReason([$idle])['type'] ?? '') !== 'end_turn'
        ) {
            return null;
        }

        return [
            // The attempt that opened the session: what was created for it is found under its name (Resources).
            'attempt_id' => $payload['session_base']['attempt_id'] ?? $payload['attempt_id'],
            'works' => [$previous['id'], ...($payload['session_base']['works'] ?? [])],
            'usage' => $session['usage'],
            'after' => $idle['processed_at'] ?? '',
            'files' => array_column($files, 'id'),
            'outcomes' => count($session['outcome_evaluations'] ?? []),
            'stopped' => $previous['status'] === 'cancelled',
        ];
    }

    /**
     * Collaborators whose part is done make room: a session holds twenty-five at a time, the finished ones included.
     *
     * @return list<string> those of the works before
     */
    private function dismissTeam(array $mission): array
    {
        if (empty($mission['payload']['configuration']['profile']['anthropic']['agents'])) {
            return [];
        }
        $path = '/sessions/' . ManagedAgentsClient::id($mission['payload']['session_id']) . '/threads';
        $known = [];
        foreach (iterator_to_array($this->client->pages($path), false) as $thread) {
            if (empty($thread['parent_thread_id'])) {
                continue;
            }
            $known[] = $thread['id'];
            if (($thread['status'] ?? '') !== 'idle' || !empty($thread['archived_at'])) {
                continue;
            }
            try {
                $this->client->request('POST', $path . '/' . ManagedAgentsClient::id($thread['id']) . '/archive');
            } catch (MissionException $error) {
                // Kept as it is: it only takes a place.
                if (!ManagedAgentsClient::rejected($error)) {
                    throw $error;
                }
            }
        }

        return $known;
    }
}
