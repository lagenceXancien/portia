<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
/** Called only with the run lease held and an inactive provider session. */
final class MissionRecovery
{
    public function __construct(private MissionStore $store, private MissionAccess $access, private RuntimeProfile $profile) {}
    public function recover(array $mission): ?array
    {
        $p = $mission['payload'];
        if (empty($p['technical_restart_required']) || !empty($p['context_revoked']) || !empty($p['cancel_requested'])
            || !isset($p['current_provider_credits'], $p['observed_credits']) || $p['observed_credits'] >= $p['credit_cap']
            || ($p['automatic_recoveries'] ?? 0) >= (int) $this->profile->get('max_automatic_recoveries', 2)) { return null; }
        $this->profile->admit($mission['workspace_id']); $this->access->audience($mission);
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if (!in_array($operation['status'], ['done', 'failed', 'rejected'], true)) { return null; }
        }
        return $this->store->transaction(function () use ($mission, $p) {
            $this->store->releaseSessionSlot($mission);
            $mission['payload']['execution_status'] = 'failed';
            $resumed = (new MissionAttempts($this->store))->begin($mission, $p['configuration'], 'technical:' . $p['attempt_id']);
            $resumed['payload']['automatic_recoveries'] = ($p['automatic_recoveries'] ?? 0) + 1;
            unset($resumed['payload']['technical_restart_required']); $resumed = $this->store->save($resumed);
            // Only instructions whose authors still belong to the authorized audience.
            $instructions = [];
            foreach (array_reverse(iterator_to_array($this->store->all('command', $mission['workspace_id'], $mission['id']), false)) as $command) {
                if (($command['payload']['type'] ?? '') !== 'message' || $command['status'] === 'rejected') { continue; }
                if ($command['owner_id'] !== $mission['owner_id'] && !in_array($command['owner_id'], $p['collaborators'] ?? [], true)) { continue; }
                $instructions[] = (string) ($command['payload']['text'] ?? '');
                if ($command['status'] === 'pending') { $command['status'] = 'rejected'; $this->store->save($command); }
            }
            $text = mb_substr(implode("\n", $instructions ?: [$p['prompt']]), -80000);
            $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'technical-input:' . $resumed['payload']['attempt_id'],
                ['type' => 'message', 'text' => "Reprise après interruption technique. Les actions déjà confirmées seront reconnues par Avatawork.\n" . $text], $mission['id']);
            return $resumed;
        });
    }
}
