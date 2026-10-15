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
    public function send(array $mission, array $event, string $key): void
    {
        $sid = ManagedAgentsClient::id($mission['payload']['session_id']);
        $path = '/sessions/' . $sid . '/events';
        $fingerprint = MissionStore::fingerprint($event);
        $row = $this->store->create('provider_command', $mission['workspace_id'], $mission['owner_id'],
            $mission['payload']['attempt_id'] . ':' . $key, ['fingerprint' => $fingerprint], $mission['id']);
        if ($row['payload']['fingerprint'] !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
        if ($row['status'] === 'done') { return; }
        $events = iterator_to_array($this->client->pages($path), false);
        $matches = [];
        if ($row['payload']['started'] ?? false) {
            foreach ($events as $candidate) {
                if (in_array($candidate['id'], $row['payload']['baseline'], true)) { continue; }
                if (MissionStore::fingerprint(array_intersect_key($candidate, $event)) === $fingerprint) { $matches[] = $candidate; }
            }
            if (count($matches) > 1) { throw new MissionException('provider_command_requires_reconciliation'); }
            // Not there yet, and the request may still be on its way: look again on the next pass.
            if ($matches === [] && time() - (int) ($row['payload']['started_at'] ?? 0) < self::RESEND_AFTER) { throw new MissionException('provider_command_unconfirmed'); }
        }
        if ($matches === []) {
            $row['payload']['baseline'] = array_column($events, 'id');
            $row['payload']['started'] = true; $row['payload']['started_at'] = time(); $row = $this->store->save($row);
            try { $this->client->request('POST', $path, ['events' => [$event]]); }
            catch (\Throwable $e) {
                if (ManagedAgentsClient::rejected($e)) { $row['payload']['started'] = false; $this->store->save($row); }
                throw $e;
            }
        }
        $row['status'] = 'done'; $this->store->save($row);
    }
}
