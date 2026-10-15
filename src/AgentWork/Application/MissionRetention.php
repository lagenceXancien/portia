<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\ORM\EntityManagerInterface;
use Ai\Domain\Entities\DocumentEntity;
use Shared\Domain\ValueObjects\Id;

/** Independent durable deadlines; provider usage never postpones content deadlines. */
final class MissionRetention
{
    public function __construct(private MissionStore $store, private MissionPrivacyGuard $guard, private EntityManagerInterface $em) {}
    public static function schedule(MissionStore $store, array $mission): void
    {
        $anchor = $mission['payload']['finished_at'] ?? null;
        if (!is_int($anchor)) { return; }
        foreach (MissionRetentionRules::CATEGORIES as $category) {
            $days = $mission['payload']['retention']['categories'][$category]['days'] ?? null;
            $attempt = $mission['payload']['attempt_number'] ?? 1;
            $store->transaction(function () use ($store, $mission, $attempt, $anchor, $category, $days): void {
            $job = $store->create('retention', $mission['workspace_id'], MissionAccountingArchive::OWNER, $mission['id'] . ':' . $attempt . ':' . $anchor . ':' . $category,
                ['category' => $category, 'anchor' => $anchor, 'attempt_number' => $attempt, 'policy_version' => $mission['payload']['retention']['version'] ?? null], $mission['id']);
            if ($job['revision'] !== 1) { return; }
            if (!is_int($days)) { $job['status'] = 'blocked'; $job['payload']['error'] = 'retention_policy_required:' . $category; }
            else { $job['next_at'] = $anchor + $days * 86400; }
            $store->save($job);
            });
        }
    }
    public function dispatch(): void
    {
        $this->archives();
        foreach ($this->store->due('retention', 40) as $job) {
            $lease = $this->store->claim($job['id'], 120); if (!$lease) { continue; }
            try {
                $mission = $this->store->get($job['parent_id']);
                if (($mission['payload']['finished_at'] ?? null) !== $job['payload']['anchor'] || ($mission['payload']['attempt_number'] ?? 1) !== $job['payload']['attempt_number']) { $job['status'] = 'superseded'; $this->store->save($job); continue; }
                if (!in_array($mission['payload']['execution_status'] ?? $mission['status'], ['succeeded', 'failed', 'cancelled'], true)) { throw new MissionException('retention_mission_active'); }
                $this->guard->assert($this->guard->subjects($mission));
                $category = $job['payload']['category'];
                // Recheck even a partially created legacy job before destructive work.
                $days = $mission['payload']['retention']['categories'][$category]['days'] ?? null;
                if (!is_int($days) || $days < 0) {
                    $job['status'] = 'blocked'; $job['payload']['error'] = 'retention_policy_required:' . $category;
                    $this->store->save($job); continue;
                }
                $deadline = $job['payload']['anchor'] + $days * 86400;
                if ($deadline > time()) { $job['next_at'] = $deadline; $this->store->save($job); continue; }
                MissionRetentionRules::assertMinimum($mission, $category, time());
                if (in_array($category, ['traces', 'provider'], true)) {
                    $cleanup = $this->store->create('cleanup', $mission['workspace_id'], MissionAccountingArchive::OWNER, $job['id'], ['category' => $category], $mission['id']);
                    if ($cleanup['status'] !== 'done') { throw new MissionException($cleanup['payload']['error'] ?? 'retention_cleanup_pending'); }
                } elseif ($category === 'deliverables') {
                    $pending = false;
                    foreach ($this->store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
                        if (empty($artifact['payload']['document_id'])) { continue; }
                        $document = $this->em->find(DocumentEntity::class, new Id($artifact['payload']['document_id']));
                        if (!$document) { continue; }
                        if (($document->getMeta('agent_privacy_decision')['retention_job'] ?? null) === $job['id'] && ($document->getMeta('agent_privacy_decision')['fingerprint'] ?? '') === $document->missionShareFingerprint()) { continue; }
                        if (!$document->hasMeta('agent_privacy_review')) {
                            $document->addMeta('agent_privacy_review', ['required' => true, 'reason' => 'retention_expired', 'retention_job' => $job['id'], 'subject_digests' => $this->guard->subjects($mission)]);
                            $document->removeMeta('agent_share_validation'); $document->setVisibility(\Ai\Domain\ValueObjects\Visibility::PRIVATE);
                        } else {
                            $review = $document->getMeta('agent_privacy_review');
                            $review['retention_job'] = $job['id'];
                            $review['subject_digests'] = array_values(array_unique([...($review['subject_digests'] ?? []), ...$this->guard->subjects($mission)]));
                            $document->addMeta('agent_privacy_review', $review);
                        }
                        $pending = true;
                    }
                    $this->em->flush();
                    if ($pending) { throw new MissionException('retention_deliverable_review_required'); }
                } elseif ($category === 'accounting') {
                    $this->store->transaction(function () use ($mission) {
                    $mission = $this->store->get($mission['id']); $mission = $this->store->save($mission);
                    if (($mission['payload']['charged_credits'] ?? null) === null || ($mission['payload']['cleanup_status'] ?? '') !== 'done') { throw new MissionException('retention_accounting_reconciliation_required'); }
                    // Billing retains its own ledger and rules. Only AgentWork evidence expires here.
                    foreach (['credit_correction', 'operator_command', 'operation_review'] as $kind) {
                        foreach (iterator_to_array($this->store->all($kind, $mission['workspace_id'], $mission['id']), false) as $record) { $this->store->delete($record['id']); }
                    }
                    foreach (['cost_evidence', 'reservations', 'settled_reservations'] as $field) { unset($mission['payload'][$field]); }
                    $mission['payload']['accounting_expired_at'] = time(); $this->store->save($mission);
                    });
                }
                $job['status'] = 'done'; unset($job['payload']['error']); $this->store->save($job);
            } catch (\Throwable $error) {
                $job = $this->store->get($job['id']); $job['payload']['error'] = $error instanceof MissionException ? $error->reason : 'retention_unavailable';
                if ($error instanceof MissionException && $error->reason === 'mission_resource_not_found') { $job['status'] = 'superseded'; }
                $job['next_at'] = time() + 300; $this->store->save($job);
            } finally { $this->store->release($job['id'], $lease); }
        }
    }

    private function archives(): void
    {
        // Legacy archives are inventoried without inventing the policy they lack.
        foreach ($this->em->getConnection()->fetchFirstColumn("SELECT a.id FROM agent_work_record a WHERE a.kind = 'accounting' AND NOT EXISTS (SELECT 1 FROM agent_work_record j WHERE j.kind = 'accounting_retention' AND j.parent_id = a.id) ORDER BY a.id LIMIT 100") as $id) {
            MissionAccountingArchive::scheduleExpiry($this->store, $this->store->get($id));
        }
        foreach ($this->store->due('accounting_retention', 40) as $job) {
            $lease = $this->store->claim($job['id'], 120); if (!$lease) { continue; }
            try {
                $this->store->transaction(function () use (&$job): void {
                    $archive = $this->store->get($job['parent_id'], $job['workspace_id']);
                    if ($archive['kind'] !== 'accounting') { throw new MissionException('accounting_archive_required'); }
                    $archive = $this->store->save($archive); // serialize with financial corrections
                    $policy = $archive['payload']['accounting_retention'] ?? [];
                    $rule = $policy['rule'] ?? []; $days = $rule['days'] ?? null; $anchor = $policy['anchor'] ?? null;
                    if (!is_int($days) || $days < 0 || !is_int($anchor) || empty($policy['version'])) { throw new MissionException('retention_policy_required:accounting'); }
                    if ($days < ($rule['minimum_days'] ?? 0) || (isset($rule['maximum_days']) && $days > $rule['maximum_days'])) { throw new MissionException('retention_constraints_conflict:accounting'); }
                    if ($anchor + $days * 86400 > time()) { $job['next_at'] = $anchor + $days * 86400; $this->store->save($job); return; }
                    $this->guard->assert($archive['payload']['privacy_subject_digests'] ?? []);
                    if (($archive['payload']['charged_credits'] ?? null) === null) { throw new MissionException('retention_accounting_reconciliation_required'); }
                    foreach (['credit_correction', 'operator_command', 'operation_review'] as $kind) {
                        foreach (iterator_to_array($this->store->all($kind, $archive['workspace_id'], $archive['id']), false) as $record) { $this->store->delete($record['id']); }
                    }
                    // The independent Billing ledger keeps its own retention policy.
                    $this->store->delete($archive['id']);
                    $job['status'] = 'done'; $job['payload'] = ['completed_at' => time()]; $this->store->save($job);
                });
            } catch (\Throwable $error) {
                $job = $this->store->get($job['id']);
                $reason = $error instanceof MissionException ? $error->reason : 'accounting_cleanup_unavailable';
                $job['payload']['error'] = $reason;
                if (str_starts_with($reason, 'retention_policy_required') || str_starts_with($reason, 'retention_constraints_conflict')) { $job['status'] = 'blocked'; }
                elseif ($reason === 'mission_resource_not_found') { $job['status'] = 'superseded'; }
                $job['next_at'] = time() + 300; $this->store->save($job);
            } finally { $this->store->release($job['id'], $lease); }
        }
    }
}
