<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Domain\Provider;
/** Inclusive processed-at cursors survive reconnects; IDs deduplicate the overlapping page. */
final class EventHistory
{
    public function __construct(private MissionStore $store, private ManagedAgentsClient $client) {}
    public function read(array $mission, ?string $thread = null): array
    {
        $sid = ManagedAgentsClient::id($mission['payload']['session_id']);
        $scope = Provider::ANTHROPIC . ':' . $sid . ':' . ($thread ?? 'primary');
        $cursor = $this->store->create('provider_cursor', $mission['workspace_id'], $mission['owner_id'], $scope, [], $mission['id']);
        $query = $thread === null ? ['order' => 'asc'] : [];
        // Thread history exposes pagination only; the session time filter is not accepted there.
        if ($thread === null && isset($cursor['payload']['processed_at'])) { $query['created_at'] = ['gte' => $cursor['payload']['processed_at']]; }
        $path = '/sessions/' . $sid . ($thread === null ? '' : '/threads/' . ManagedAgentsClient::id($thread)) . '/events';
        $latest = $cursor['payload']['processed_at'] ?? null; $sequence = (int) ($cursor['payload']['sequence'] ?? 0);
        foreach ($this->client->pages($path, $query) as $event) {
            if (empty($event['id']) || empty($event['processed_at'])) { continue; }
            // Thinking is a progress signal only; never persist hidden reasoning or credentials.
            if (($event['type'] ?? '') === 'agent.thinking') { $event = array_intersect_key($event, array_flip(['id', 'type', 'processed_at'])); }
            $event = self::withoutInlineData($event);
            $row = $this->store->create('provider_event', $mission['workspace_id'], $mission['owner_id'], $scope . ':' . $event['id'],
                ['scope' => $scope, 'event' => $event, 'sequence' => ++$sequence], $mission['id'], 'done');
            if ($latest === null || strcmp($event['processed_at'], $latest) > 0) { $latest = $event['processed_at']; }
        }
        $cursor['payload']['sequence'] = $sequence; $cursor['payload']['processed_at'] = $latest; $this->store->save($cursor);
        $events = [];
        foreach ($this->store->all('provider_event', $mission['workspace_id'], $mission['id']) as $row) {
            if (($row['payload']['scope'] ?? null) === $scope) { $events[] = $row['payload']['event'] + ['avatawork_sequence' => $row['payload']['sequence'] ?? 0]; }
        }
        usort($events, fn ($a, $b) => [ $a['processed_at'], $a['avatawork_sequence'] ] <=> [ $b['processed_at'], $b['avatawork_sequence'] ]);
        return $events;
    }
    /** Inline base64 files (images, documents) are dropped: nothing reads them back, and they weigh megabytes. */
    public static function withoutInlineData(array $value): array
    {
        if (($value['type'] ?? null) === 'base64' && isset($value['data'])) { return ['type' => 'base64', 'media_type' => $value['media_type'] ?? null, 'data' => '', 'omitted' => true]; }
        foreach ($value as $key => $item) { if (is_array($item)) { $value[$key] = self::withoutInlineData($item); } }
        return $value;
    }
    /**
     * A turn stopped by the model's safeguards reads `refusal`, whichever field says it: either can be
     * the only sign, and `stop_details` may come with `end_turn`. A call that waits on us is still
     * answered first.
     */
    public static function stopReason(array $events): ?array
    {
        $reason = null;
        foreach ($events as $event) {
            if (($event['type'] ?? '') === 'session.status_idle') {
                $reason = $event['stop_reason'] ?? null;
                $refused = ($event['stop_details']['type'] ?? '') === 'refusal';
                if ($refused && ($reason['type'] ?? '') !== 'requires_action') {
                    $reason = ['type' => 'refusal', 'category' => $event['stop_details']['category'] ?? null];
                }
            }
            elseif (in_array($event['type'] ?? '', ['session.status_running', 'session.status_terminated', 'session.status_rescheduling'], true)) { $reason = null; }
        }
        return $reason;
    }
}
