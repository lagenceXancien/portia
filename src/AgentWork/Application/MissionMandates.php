<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
/**
 * Un mandat est un consentement daté : quelqu'un a autorisé des lancements
 * sans témoin, jusqu'à une échéance, sur une demande précise.
 *
 * Il portait aussi deux montants. Ils sont devenus optionnels : sans eux, un
 * lancement puise dans la réserve de l'espace comme une demande du chat, et
 * c'est l'alerte de réserve qui prévient. Un mandat qui les porte encore reste
 * borné comme avant.
 */
final class MissionMandates
{
    public function __construct(private MissionStore $store) {}
    public function create(string $workspace, string $owner, array $input, string $key): array
    {
        $cap = $input['per_mission_cap'] ?? null; $total = $input['total_cap'] ?? null;
        if (($input['accepted'] ?? false) !== true || !is_int($input['expires_at'] ?? null) || $input['expires_at'] <= time() || !is_array($input['mission'] ?? null)) { throw new MissionException('bounded_mandate_required', 422); }
        if ($cap !== null || $total !== null) {
            if (!is_numeric($cap) || !is_numeric($total) || !is_finite((float) $cap) || !is_finite((float) $total) || $cap <= 0 || $total < $cap) { throw new MissionException('bounded_mandate_required', 422); }
            $cap = (float) $cap; $total = (float) $total;
        }
        $payload = ['per_mission_cap' => $cap, 'total_cap' => $total, 'expires_at' => $input['expires_at'],
            'mission_fingerprint' => MissionStore::fingerprint($input['mission']), 'authorized_scope' => self::scope($input['mission']), 'committed' => 0.0, 'accepted_at' => time()];
        $row = $this->store->create('mandate', $workspace, $owner, $owner . ':' . $key, $payload, status: 'active');
        foreach (['per_mission_cap', 'total_cap', 'expires_at', 'mission_fingerprint'] as $field) { if ($row['payload'][$field] != $payload[$field]) { throw new MissionException('idempotency_payload_mismatch'); } }
        return $row;
    }
    public function admit(string $id, string $workspace, string $owner, array $definition, string $key, callable $launch): array
    {
        return $this->store->transaction(function () use ($id, $workspace, $owner, $definition, $key, $launch) {
            $mandate = $this->store->get($id, $workspace); $p = $mandate['payload'];
            if ($mandate['kind'] !== 'mandate' || $mandate['owner_id'] !== $owner) { throw new MissionException('mandate_not_found', 404); }
            if ($p['mission_fingerprint'] !== MissionStore::fingerprint($definition)) { throw new MissionException('idempotency_payload_mismatch'); }
            $existing = $this->store->byKey('mandate_use', $workspace, $id . ':' . $key);
            if ($existing) { return $this->store->get($existing['payload']['mission_id'], $workspace); }
            if ($mandate['status'] !== 'active' || $p['expires_at'] <= time()) { throw new MissionException('mandate_requires_renewal'); }
            // Sans montants, rien à engager : le lancement puise dans la réserve.
            $cap = $p['per_mission_cap'] === null ? 0.0 : (float) ($definition['credit_cap'] ?? 0);
            if ($p['per_mission_cap'] !== null && ($cap <= 0 || $cap > $p['per_mission_cap'] || $p['committed'] + $cap > $p['total_cap'])) { throw new MissionException('mandate_requires_renewal'); }
            $mandate['payload']['committed'] += $cap;
            $this->store->save($mandate); // CAS serializes simultaneous admissions.
            $mission = $launch();
            $this->store->create('mandate_use', $workspace, $owner, $id . ':' . $key, ['mission_id' => $mission['id'], 'mandate_id' => $id, 'amount' => $cap], $mission['id'], 'committed');
            return $mission;
        });
    }
    /** A renewal is new consent. Existing commitments remain on the old ledger. */
    public function renew(string $id, string $workspace, string $owner, array $input, string $key): array
    {
        return $this->store->transaction(function () use ($id, $workspace, $owner, $input, $key) {
            $previous = $this->store->get($id, $workspace);
            if ($previous['kind'] !== 'mandate' || $previous['owner_id'] !== $owner) { throw new MissionException('mandate_not_found', 404); }
            $request = $this->store->create('mandate_renewal', $workspace, $owner, $owner . ':' . $key,
                ['fingerprint' => MissionStore::fingerprint([$id, $input])], $id);
            if ($request['payload']['fingerprint'] !== MissionStore::fingerprint([$id, $input])) { throw new MissionException('idempotency_payload_mismatch'); }
            if ($request['status'] === 'done') { return $this->store->get($request['payload']['successor_id'], $workspace); }
            if (!empty($previous['payload']['successor_id'])) { throw new MissionException('mandate_already_renewed', 409); }
            $renewed = $this->create($workspace, $owner, $input, 'renewal:' . $request['id']);
            $renewed['payload']['previous_id'] = $id;
            $renewed['payload']['version'] = ($previous['payload']['version'] ?? 1) + 1;
            $renewed = $this->store->save($renewed);
            $previous['status'] = 'revoked'; $previous['payload']['successor_id'] = $renewed['id']; $this->store->save($previous);
            foreach ($this->store->all('trigger', $workspace) as $trigger) {
                if ($trigger['owner_id'] !== $owner || ($trigger['payload']['mandate_id'] ?? '') !== $id) { continue; }
                $trigger['status'] = 'disabled';
                if (MissionStore::fingerprint($trigger['payload']['mission']) === $renewed['payload']['mission_fingerprint']) {
                    $trigger['payload']['mandate_id'] = $renewed['id'];
                }
                $this->store->save($trigger);
            }
            $request['status'] = 'done'; $request['payload']['successor_id'] = $renewed['id']; $this->store->save($request);
            return $renewed;
        });
    }
    public function settle(array $mission): void
    {
        if (($mission['payload']['charged_credits'] ?? null) === null) { return; }
        $this->store->transaction(function () use ($mission) {
            foreach ($this->store->all('mandate_use', $mission['workspace_id'], $mission['id']) as $use) {
                if ($use['status'] === 'settled') { continue; }
                $mandate = $this->store->get($use['payload']['mandate_id'], $mission['workspace_id']);
                $charged = min($use['payload']['amount'], max(0, $mission['payload']['charged_credits'] - ($use['payload']['charged_base'] ?? 0)));
                $mandate['payload']['committed'] -= $use['payload']['amount'] - $charged; $this->store->save($mandate);
                $use['payload']['charged'] = $charged; $use['status'] = 'settled'; $this->store->save($use);
            }
        });
    }
    /** Called inside the same transaction as the continuation credit reservation. */
    public function continueMission(array $mission, array $configuration, string $mandateId, string $key): void
    {
        $uses = iterator_to_array($this->store->all('mandate_use', $mission['workspace_id'], $mission['id']), false);
        if ($uses === []) { return; }
        if ($mission['payload']['charged_credits'] === null) {
            foreach ($uses as $use) {
                if ($use['status'] !== 'committed') { continue; }
                $active = $this->store->get($use['payload']['mandate_id'], $mission['workspace_id']);
                if ($active['status'] !== 'active' || $active['payload']['expires_at'] <= time()) { throw new MissionException('mandate_requires_renewal'); }
                if (($active['payload']['authorized_scope'] ?? null) !== self::scope($configuration)) { throw new MissionException('continuation_mandate_scope_mismatch'); }
            }
            return;
        }
        $mandate = $this->store->get($mandateId, $mission['workspace_id']);
        if ($mandate['kind'] !== 'mandate' || $mandate['owner_id'] !== $mission['owner_id']) { throw new MissionException('mandate_not_found', 404); }
        $previousIds = array_column(array_column($uses, 'payload'), 'mandate_id');
        $ancestor = $mandate; $seen = [];
        while (!in_array($ancestor['payload']['previous_id'] ?? '', $previousIds, true)) {
            $previous = $ancestor['payload']['previous_id'] ?? '';
            if ($previous === '' || isset($seen[$previous]) || count($seen) >= 1000) { throw new MissionException('continuation_mandate_scope_mismatch'); }
            $seen[$previous] = true; $ancestor = $this->store->get($previous, $mission['workspace_id']);
            if ($ancestor['kind'] !== 'mandate' || $ancestor['owner_id'] !== $mission['owner_id']) { throw new MissionException('mandate_not_found', 404); }
        }
        if (($mandate['payload']['authorized_scope'] ?? null) !== self::scope($configuration)) { throw new MissionException('continuation_mandate_scope_mismatch'); }
        $base = (float) $mission['payload']['charged_credits'];
        $bounded = $mandate['payload']['per_mission_cap'] !== null;
        $amount = $bounded ? (float) $mission['payload']['credit_cap'] - $base : 0.0;
        if ($mandate['status'] !== 'active' || $mandate['payload']['expires_at'] <= time()) { throw new MissionException('mandate_requires_renewal'); }
        if ($bounded && ($amount <= 0 || $mission['payload']['credit_cap'] > $mandate['payload']['per_mission_cap'])) { throw new MissionException('mandate_requires_renewal'); }
        $existing = $this->store->byKey('mandate_use', $mission['workspace_id'], $mandateId . ':continuation:' . $key);
        if ($existing) {
            if ($existing['parent_id'] !== $mission['id'] || (float) $existing['payload']['charged_base'] !== $base || (float) $existing['payload']['amount'] !== $amount) { throw new MissionException('idempotency_payload_mismatch'); }
            return;
        }
        if ($bounded && $mandate['payload']['committed'] + $amount > $mandate['payload']['total_cap']) { throw new MissionException('mandate_requires_renewal'); }
        $mandate['payload']['committed'] += $amount; $this->store->save($mandate);
        $this->store->create('mandate_use', $mission['workspace_id'], $mission['owner_id'], $mandateId . ':continuation:' . $key,
            ['mission_id' => $mission['id'], 'mandate_id' => $mandateId, 'amount' => $amount, 'charged_base' => $base], $mission['id'], 'committed');
    }
    private static function scope(array $definition): string
    {
        return MissionStore::fingerprint(['model' => $definition['model'] ?? '', 'sources' => $definition['sources'] ?? [],
            'tools' => $definition['tools'] ?? [], 'connections' => $definition['connections'] ?? [],
            'configuration_id' => $definition['configuration_id'] ?? $definition['published_version_id'] ?? null]);
    }
}
