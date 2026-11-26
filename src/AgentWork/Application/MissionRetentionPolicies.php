<?php
declare(strict_types=1);
namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;

/** Published snapshots do not silently change existing missions or archives. */
final class MissionRetentionPolicies
{
    public function __construct(private MissionStore $store, private RuntimeProfile $profile) {}
    public function current(UserEntity $actor): array
    {
        $this->admin($actor, AdminPermission::AGENTS_VIEW);
        return $this->profile->get('retention', []);
    }
    public function publish(UserEntity $actor, array $input, string $key): array
    {
        $this->admin($actor);
        $policy = $input['policy'] ?? null;
        if (!is_array($policy) || !is_string($policy['version'] ?? null) || trim($policy['version']) === '' || ($input['reviewed'] ?? false) !== true) { throw new MissionException('retention_policy_review_required', 422); }
        foreach (['platform', 'offers', 'workspaces'] as $section) { if (isset($policy[$section]) && !is_array($policy[$section])) { throw new MissionException('retention_constraints_invalid', 422); } }
        $baseline = $this->profile->baseRetention();
        foreach (MissionRetentionRules::CATEGORIES as $category) {
            $floor = $baseline['platform'][$category] ?? []; $rule = $policy['platform'][$category] ?? [];
            if (($rule['minimum_days'] ?? 0) < ($floor['minimum_days'] ?? 0) || (isset($floor['maximum_days']) && (!isset($rule['maximum_days']) || $rule['maximum_days'] > $floor['maximum_days']))) { throw new MissionException('retention_platform_constraints_conflict:' . $category, 422); }
            if (($rule['workspace_override_allowed'] ?? false) && ($floor['workspace_override_allowed'] ?? false) !== true) { throw new MissionException('retention_workspace_override_forbidden:' . $category, 422); }
        }
        // Refuse contradictory inheritance before publication, including future offer changes.
        foreach (array_unique(['', ...array_keys($policy['workspaces'] ?? [])]) as $workspace) {
            foreach ([null, ...array_keys($policy['offers'] ?? [])] as $offer) { MissionRetentionRules::resolve($policy, (string) $workspace, $offer === null ? null : (string) $offer); }
        }
        return $this->store->transaction(function () use ($actor, $input, $key, $policy): array {
            $dedup = $actor->getId() . ':' . $key; $fingerprint = MissionStore::fingerprint($input);
            $existing = $this->store->byKey('retention_policy', 'platform', $dedup);
            if ($existing) { if ($existing['payload']['fingerprint'] !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); } return $existing; }
            $pointer = $this->store->create('retention_current', 'platform', MissionAccountingArchive::OWNER, 'current', []);
            $pointer = $this->store->save($pointer);
            $current = $this->profile->get('retention', []);
            if (($input['previous_version'] ?? null) !== ($current['version'] ?? null) || $policy['version'] === ($current['version'] ?? null)) { throw new MissionException('retention_policy_review_stale', 409); }
            foreach ($this->store->all('retention_policy', 'platform') as $old) { if ($old['payload']['policy']['version'] === $policy['version']) { throw new MissionException('retention_version_exists', 409); } }
            $published = $this->store->create('retention_policy', 'platform', (string) $actor->getId(), $dedup, ['policy' => $policy, 'fingerprint' => $fingerprint], status: 'published');
            $pointer['payload']['policy_id'] = $published['id']; $this->store->save($pointer);
            return $published;
        });
    }
    public function adopt(UserEntity $actor, array $input, string $key): array
    {
        $this->admin($actor);
        return $this->store->transaction(function () use ($actor, $input, $key): array {
            $resource = $this->store->get((string) ($input['resource_id'] ?? ''));
            if (!in_array($resource['kind'], ['mission', 'accounting'], true)) { throw new MissionException('mission_not_found', 404); }
            $fingerprint = MissionStore::fingerprint($input);
            $command = $this->store->create('retention_adoption', $resource['workspace_id'], (string) $actor->getId(), $actor->getId() . ':' . $key, ['fingerprint' => $fingerprint], $resource['id']);
            if ($command['payload']['fingerprint'] !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
            if ($command['status'] === 'done') { return $command; }
            $policy = $this->profile->get('retention', []);
            if (($input['reviewed'] ?? false) !== true || ($input['version'] ?? null) !== ($policy['version'] ?? null)) { throw new MissionException('retention_policy_review_stale', 409); }
            // A legacy offer is an explicit, justified administrative choice.
            $offer = $resource['payload']['retention_offer_id'] ?? null;
            if (!empty($policy['offers']) && $offer === null) {
                if (empty($input['offer_id']) || trim((string) ($input['offer_evidence'] ?? '')) === '') { throw new MissionException('legacy_offer_evidence_required', 422); }
                $offer = $input['offer_id'] === 'none' ? null : (string) $input['offer_id'];
                if ($offer !== null && !isset($policy['offers'][$offer])) { throw new MissionException('retention_offer_unknown', 422); }
                $command['payload']['offer_evidence'] = trim($input['offer_evidence']); $command['payload']['offer_id'] = $offer;
            }
            $resolved = MissionRetentionRules::resolve($policy, $resource['workspace_id'], $offer);
            $command['payload']['previous_policy'] = $resource['payload']['accounting_retention'] ?? $resource['payload']['retention'] ?? null;
            $command['payload']['published_version'] = $policy['version'];
            if ($resource['kind'] === 'accounting') {
                $old = $resource['payload']['accounting_retention']['rule'] ?? [];
                if (isset($old['days'])) { throw new MissionException('retention_policy_already_assigned', 409); }
                $this->respectPrevious($resolved['categories']['accounting'], $old, 'accounting');
                $resource['payload']['accounting_retention'] = ['version' => $resolved['version'], 'rule' => $resolved['categories']['accounting'], 'anchor' => $resource['payload']['accounting_retention']['anchor'] ?? $resource['created_at']];
            } else {
                foreach (MissionRetentionRules::CATEGORIES as $category) {
                    $old = $resource['payload']['retention']['categories'][$category] ?? [];
                    if (isset($old['days'])) { $resolved['categories'][$category] = $old; }
                    else { $this->respectPrevious($resolved['categories'][$category], $old, $category); }
                }
                $resource['payload']['retention'] = $resolved;
            }
            $this->store->save($resource);
            foreach (['retention', 'accounting_retention'] as $kind) {
                foreach ($this->store->all($kind, $resource['workspace_id'], $resource['id']) as $job) {
                    if ($job['status'] !== 'blocked') { continue; }
                    $job['status'] = 'pending'; $job['next_at'] = 0; $this->store->save($job);
                }
            }
            $command['status'] = 'done'; return $this->store->save($command);
        });
    }
    private function respectPrevious(array $rule, array $previous, string $category): void
    {
        if (($rule['minimum_days'] ?? 0) < ($previous['minimum_days'] ?? 0)
            || (isset($previous['maximum_days']) && (!isset($rule['maximum_days']) || $rule['maximum_days'] > $previous['maximum_days']))) { throw new MissionException('retention_constraints_conflict:' . $category); }
    }
    /** Reading needs admin.agents.view, publishing needs admin.agents.manage (admin roles, lot 4). */
    private function admin(UserEntity $user, AdminPermission $right = AdminPermission::AGENTS_MANAGE): void
    {
        if (!$user->canAdmin($right)) { throw new MissionException('platform_administrator_required', 403); }
    }
}
