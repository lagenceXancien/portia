<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Application\AgentMemories;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
final class DreamExecution
{
    public function __construct(private MissionStore $store, private ManagedAgentsClient $client, private AgentMemories $memories, private ?Resources $resources = null) {}
    /** Null means still running/reconciling; terminal results carry the complete pipeline cost once. */
    public function tick(array $mission, bool $stop): ?array
    {
        $c = $mission['payload']['configuration'];
        $row = $this->store->create('dream', $mission['workspace_id'], $mission['owner_id'], $mission['payload']['attempt_id'], [], $mission['id']);
        $instructions = $mission['payload']['prompt'] . "\nRéférence de consolidation Avatawork : " . $row['id'];
        if (empty($row['payload']['remote_id'])) {
            if (empty($row['payload']['started']) && $stop) { return ['status' => 'cancelled', 'cost' => 0.0]; }
            if (!empty($row['payload']['started'])) {
                $matches = array_values(array_filter(iterator_to_array($this->client->pages('/dreams'), false), fn ($d) => ($d['instructions'] ?? '') === $instructions));
                if (count($matches) !== 1) { throw new MissionException('dream_creation_requires_reconciliation'); }
                $dream = $matches[0];
            } else {
                $row['payload']['model'] ??= ($this->resources ?? new Resources($this->store, $this->client))->model($mission, $c['model']);
                $row['payload']['started'] = true; $row = $this->store->save($row);
                try { $dream = $this->client->request('POST', '/dreams', ['model' => $row['payload']['model'], 'inputs' => $c['dream']['inputs'], 'instructions' => $instructions]); }
                catch (\Throwable $e) { if (ManagedAgentsClient::rejected($e)) { $row['payload']['started'] = false; $this->store->save($row); } throw $e; }
            }
            $row['payload']['remote_id'] = ManagedAgentsClient::id($dream['id']); $row = $this->store->save($row);
        }
        $dream = $this->client->request('GET', '/dreams/' . $row['payload']['remote_id']);
        $cost = self::cost($dream['usage'] ?? null, $c['profile']['credits']);
        $mission = $this->store->get($mission['id']);
        $cost = \AgentWork\Application\ProviderCostReconciliation::quote($mission, $cost);
        $mission['payload']['provider_execution_status'] = $dream['status'];
        $mission['payload']['current_provider_credits'] = $cost; $this->store->save($mission);
        $row['payload']['usage'] = $dream['usage'] ?? null; $row['payload']['session_id'] = $dream['session_id'] ?? null;
        $row['payload']['outputs'] = $dream['outputs'] ?? []; $row['payload']['provider_status'] = $dream['status'];
        if (in_array($dream['status'], ['pending', 'running'], true)) {
            unset($row['payload']['stable_after'], $row['payload']['usage_hash']); $this->store->save($row);
            if ($stop || ($cost !== null && $cost >= $mission['payload']['credit_cap'])) { $this->client->request('POST', '/dreams/' . $row['payload']['remote_id'] . '/cancel'); }
            return null;
        }
        if ($cost === null) { $this->store->save($row); throw new MissionException('usage_pending'); }
        $hash = MissionStore::fingerprint([$dream['usage'] ?? null, $cost]);
        if (($row['payload']['usage_hash'] ?? '') !== $hash) {
            $row['payload']['usage_hash'] = $hash; $row['payload']['stable_after'] = time() + 30; $this->store->save($row); return null;
        }
        if (time() < $row['payload']['stable_after']) { return null; }
        foreach ($dream['outputs'] ?? [] as $output) {
            if (($output['type'] ?? '') === 'memory_store') { $this->memories->adoptDream($mission, $output['memory_store_id']); }
        }
        $row['status'] = 'done'; $this->store->save($row);
        return ['status' => match ($dream['status']) { 'completed' => 'succeeded', 'canceled' => 'cancelled', default => 'failed' }, 'cost' => $cost];
    }
    public static function cost(?array $usage, array $rates): ?float
    {
        $total = 0.0;
        foreach (['input_tokens' => 'input', 'output_tokens' => 'output', 'cache_read_input_tokens' => 'cached_input', 'cache_creation_input_tokens' => 'dream_cache_write'] as $field => $rate) {
            if (!is_int($usage[$field] ?? null) || $usage[$field] < 0 || !is_numeric($rates[$rate] ?? null) || !is_finite((float) $rates[$rate]) || $rates[$rate] < 0) { return null; }
            $total += $usage[$field] * $rates[$rate];
        }
        return $total;
    }
}
