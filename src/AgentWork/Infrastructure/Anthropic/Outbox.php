<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
/** No undocumented HTTP idempotency assumption: reconcile sent events against persisted history. */
final class Outbox
{
    /**
     * Past this, a send that never showed in the session's history did not get there: a request lasts 60 s at most
     * (ManagedAgentsClient). t19, 02/10: a tool result whose POST was cut off blocked a team's work for good.
     */
    public const RESEND_AFTER = 120;

    public function __construct(private MissionStore $store, private ManagedAgentsClient $client) {}

    /**
     * Sends the session one event, once.
     *
     * @param list<array<string,mixed>> $before what leaves in the same request, ahead of it: both arrive, or neither
     * @return ?string the event's id in the session's history
     */
    public function send(array $mission, array $event, string $key, array $before = []): ?string
    {
        return $this->sendAll($mission, [$key => $event], $before)[$key];
    }

    /**
     * Sends the session several events in one request, each of them once: eight answers were eight requests (24/12).
     *
     * @param array<string,array<string,mixed>> $events by key
     * @return array<string,?string> their ids in the session's history
     */
    public function sendAll(array $mission, array $events, array $before = []): array
    {
        $path = '/sessions/' . ManagedAgentsClient::id($mission['payload']['session_id']) . '/events';
        $rows = [];
        foreach ($events as $key => $event) {
            $rows[$key] = $this->ready($mission, $path, $event, (string) $key);
        }
        $leaving = array_filter($rows, static fn (array $row): bool => $row['status'] !== 'done');
        if ($leaving !== []) {
            foreach ($leaving as $key => $row) {
                $row['payload'] = ['started' => true, 'started_at' => time()] + $row['payload'];
                $leaving[$key] = $this->store->save($row);
            }
            try {
                $body = [...$before, ...array_values(array_intersect_key($events, $leaving))];
                $sent = $this->client->request('POST', $path, ['events' => $body])['data'] ?? [];
            } catch (\Throwable $error) {
                foreach (ManagedAgentsClient::rejected($error) ? $leaving : [] as $row) {
                    $row['payload']['started'] = false;
                    $this->store->save($row);
                }
                throw $error;
            }
            foreach (array_keys($leaving) as $place => $key) {
                $rows[$key] = $this->arrived($leaving[$key], $sent[count($before) + $place]['id'] ?? null);
            }
        }

        return array_map(static fn (array $row): ?string => $row['payload']['event_id'] ?? null, $rows);
    }

    /** Its row in the outbox: done when the session has it already, else ready to leave. */
    private function ready(array $mission, string $path, array $event, string $key): array
    {
        $fingerprint = MissionStore::fingerprint($event);
        $row = $this->store->create(
            'provider_command',
            $mission['workspace_id'],
            $mission['owner_id'],
            $mission['payload']['attempt_id'] . ':' . $key,
            ['fingerprint' => $fingerprint],
            $mission['id'],
        );
        if ($row['payload']['fingerprint'] !== $fingerprint) {
            throw new MissionException('idempotency_payload_mismatch');
        }
        if ($row['status'] === 'done') {
            return $row;
        }
        // An answer is known by the call it answers; a message is told apart from those already there. The rest of the
        // history says nothing of it, and a long conversation carries megabytes of it.
        $known = isset($event['custom_tool_use_id']) || isset($event['tool_use_id']);
        $events = $known && empty($row['payload']['started'])
            ? [] : iterator_to_array($this->client->pages($path, ['types[]' => $event['type']]), false);
        if ($row['payload']['started'] ?? false) {
            $isThere = static fn (array $one): bool => !in_array($one['id'], $row['payload']['baseline'], true)
                && MissionStore::fingerprint(array_intersect_key($one, $event)) === $fingerprint;
            $matches = array_values(array_filter($events, $isThere));
            if (count($matches) > 1) {
                throw new MissionException('provider_command_requires_reconciliation');
            }
            if ($matches !== []) {
                return $this->arrived($row, $matches[0]['id']);
            }
            // Not there yet, and the request may still be on its way: look again on the next pass.
            if (time() - (int) ($row['payload']['started_at'] ?? 0) < self::RESEND_AFTER) {
                throw new MissionException('provider_command_unconfirmed');
            }
        }
        $row['payload']['baseline'] = array_column($events, 'id');

        return $row;
    }

    private function arrived(array $row, ?string $event): array
    {
        $row['payload']['event_id'] = $event;
        $row['status'] = 'done';

        return $this->store->save($row);
    }
}
