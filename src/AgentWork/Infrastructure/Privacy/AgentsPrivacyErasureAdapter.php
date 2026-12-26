<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Privacy;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Domain\MissionException;
use Doctrine\DBAL\Connection;
use User\Application\Privacy\ExternalPrivacyErasureAdapterInterface;
final class AgentsPrivacyErasureAdapter implements ExternalPrivacyErasureAdapterInterface
{
    public function __construct(private MissionStore $store, private AgentsClient $client, private Connection $db, private ?\Doctrine\ORM\EntityManagerInterface $em = null, private ?\AgentWork\Application\MissionPrivacyGuard $privacy = null, private ?\AgentWork\Application\MissionProviderCleanup $providerCleanup = null, private ?\AgentWork\Application\AgentMemories $memories = null, private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}
    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }
    public function systemKey(): string { return 'openai_agents'; }
    public function isReady(): bool { return $this->db->createSchemaManager()->tablesExist(['agent_work_record']); }
    public function erase(string $subjectReference): void
    {
        $digest = $this->privacy?->subjectDigest($subjectReference);
        // Archived corrections have no owner_id; their author can still be found
        // through the minimal journal reference until that author is erased.
        foreach ($this->db->fetchFirstColumn("SELECT id FROM agent_work_record WHERE kind = 'credit_correction'") as $id) {
            $correction = $this->store->get($id);
            if (($correction['payload']['actor_reference'] ?? '') !== hash('sha256', $subjectReference)) { continue; }
            if ($digest !== null) { $this->privacy->assert([$digest]); }
            unset($correction['payload']['evidence'], $correction['payload']['actor_reference']);
            $correction['payload']['personal_evidence_erased'] = true;
            $this->store->save($correction);
        }
        // Opinions and decisions can belong to another person and a document,
        // without a mission parent. Redact personal explanations but retain the
        // versioned decision needed by the document's governance state.
        foreach ($this->db->fetchFirstColumn("SELECT id FROM agent_work_record WHERE kind IN ('privacy_review', 'privacy_decision')") as $id) {
            $review = $this->store->get($id);
            if ($review['owner_id'] !== $subjectReference && ($digest === null || !in_array($digest, $review['payload']['subject_digests'] ?? [], true))) { continue; }
            if ($digest !== null) { $this->privacy->assert([$digest]); }
            $review['payload']['reason'] = $this->text('Reason removed after personal data was erased');
            unset($review['payload']['request_fingerprint']);
            $review['payload']['subject_digests'] = array_values(array_diff($review['payload']['subject_digests'] ?? [], [$digest]));
            if ($review['status'] === 'awaiting_platform') { $review['status'] = 'withdrawn'; }
            $this->store->save($review);
            if ($review['owner_id'] === $subjectReference) { $this->db->update('agent_work_record', ['owner_id' => \AgentWork\Application\MissionAccountingArchive::OWNER], ['id' => $id]); }
        }
        if ($digest !== null) { $this->privacy->assert([$digest]); }
        $this->memories?->eraseOwned($subjectReference);
        $affected = [];
        // Backfill legacy records before relying on the additive dependency index.
        foreach ($this->db->fetchFirstColumn("SELECT id FROM agent_work_record WHERE kind IN ('mission', 'preparation')") as $id) { $this->store->indexDependencies($this->store->get($id)); }
        foreach ($this->store->affectedMissions('user', $subjectReference) as $dependent) { if ($dependent['kind'] === 'preparation') { $this->store->delete($dependent['id']); } }
        foreach ([...$this->store->owned($subjectReference), ...$this->store->affectedMissions('user', $subjectReference)] as $row) { if ($row['kind'] === 'mission') { $affected[$row['id']] = $row; } }
        // Works of a conversation share a session: all are stopped before the first one deletes it.
        foreach (array_keys($affected) as $id) {
            $row = $this->store->get($id);
            $row['payload']['context_revoked'] = true;
            $row['status'] = 'cancelled';
            $affected[$id] = $this->store->save($row);
        }
        foreach ($affected as $row) {
            if ($row['kind'] !== 'mission') { continue; }
            $token = $this->store->claim($row['id'], 120);
            if (!$token) { throw new MissionException('mission_erasure_busy'); }
            $leases = [];
            try {
                $row['payload']['privacy_status'] = 'erasing'; $row['payload']['context_revoked'] = true; $row['status'] = 'cancelled'; $this->store->save($row);
                // Revoke first, then acquire the same leases used by workers and
                // business operations. An in-flight effect must finish before erasure.
                foreach (['run', 'operation', 'stream'] as $kind) {
                    foreach ($this->store->all($kind, $row['workspace_id'], $row['id']) as $child) {
                        $lease = $this->store->claim($child['id'], 120);
                        if (!$lease) { throw new MissionException('mission_erasure_busy'); }
                        $leases[$child['id']] = $lease;
                        if ($kind === 'operation' && in_array($child['status'], ['executing', 'reconciliation'], true)) { throw new MissionException('operation_reconciliation_before_cleanup'); }
                    }
                }
                $row = $this->store->get($row['id']);
                \AgentWork\Application\MissionRetentionRules::assertMinimum($row, 'traces', time());
                \AgentWork\Application\MissionRetentionRules::assertMinimum($row, 'provider', time());
                if ($this->privacy) {
                    $row['payload']['privacy_subject_digests'] = $this->privacy->subjects($row);
                    $this->privacy->assert($row['payload']['privacy_subject_digests']);
                    $row = $this->store->save($row);
                }
                ($this->providerCleanup ?? new \AgentWork\Application\MissionProviderCleanup($this->store, $this->client))->delete($row);
                $retained = $row['owner_id'] !== $subjectReference;
                foreach ($this->store->all('artifact', $row['workspace_id'], $row['id']) as $artifact) {
                    $document = isset($artifact['payload']['document_id']) ? $this->em?->find(\Ai\Domain\Entities\DocumentEntity::class, new \Shared\Domain\ValueObjects\Id($artifact['payload']['document_id'])) : null;
                    if (!$document) { continue; }
                    if ($retained || $document->getVisibility() !== \Ai\Domain\ValueObjects\Visibility::PRIVATE || ($artifact['payload']['validated_share'] ?? false)) {
                        if ((string) $document->getUser()->getId() === $subjectReference) {
                            $successor = $document->getWorkspace()->getOwner();
                            if ((string) $successor->getId() === $subjectReference) { throw new MissionException('privacy_successor_required'); }
                            $document->transferTo($successor);
                        }
                        $document->addMeta('agent_privacy_review', ['required' => true, 'reason' => 'contributor_erased', 'subject_digests' => $row['payload']['privacy_subject_digests'] ?? []]);
                        $document->addMeta('agent_retention_not_before', ($row['payload']['finished_at'] ?? $row['created_at']) + (int) ($row['payload']['retention']['categories']['deliverables']['minimum_days'] ?? 0) * 86400);
                        $document->removeMeta('agent_share_validation');
                        $document->setVisibility(\Ai\Domain\ValueObjects\Visibility::PRIVATE);
                        $this->em->persist($document);
                    }
                }
                $this->em?->flush();
                foreach ($this->store->all('credit_correction', $row['workspace_id'], $row['id']) as $correction) {
                    // Free-text evidence may describe any contributor, not just its author.
                    unset($correction['payload']['evidence']);
                    $correction['payload']['personal_evidence_erased'] = true; $this->store->save($correction);
                }
                if ($retained) {
                    foreach (['item', 'command', 'provider_command', 'provider_event', 'provider_cursor', 'provider_resource', 'attempt', 'provider_file', 'stream', 'notification', 'operator_command', 'artifact_review',
                        'operation_review', 'source_review', 'subagent', 'vault', 'vault_operation', 'vault_reconciliation'] as $kind) {
                        foreach (iterator_to_array($this->store->all($kind, $row['workspace_id'], $row['id']), false) as $child) { $this->store->delete($child['id']); }
                    }
                    // Usage is the minimal numerical evidence needed for later
                    // provider reconciliation. Strip provider/person references and
                    // transfer ownership to the retained mission owner.
                    foreach ($this->store->all('usage', $row['workspace_id'], $row['id']) as $usage) {
                        $usage['payload'] = array_intersect_key($usage['payload'], array_flip(['attempt_id', 'turn_id', 'model', 'input_tokens', 'output_tokens', 'total_tokens', 'credits', 'tool']));
                        $usage['payload']['personal_metadata_erased'] = true;
                        $this->store->save($usage);
                        $this->db->update('agent_work_record', ['owner_id' => $row['owner_id']], ['id' => $usage['id']]);
                    }
                    foreach ($this->store->all('operation', $row['workspace_id'], $row['id']) as $operation) {
                        $operation['payload'] = ['result' => ['credits' => $operation['payload']['result']['credits'] ?? null]];
                        $this->store->save($operation);
                        // The deleted actor must not cause the minimal cost record to be removed below.
                        $this->db->update('agent_work_record', ['owner_id' => $row['owner_id']], ['id' => $operation['id']]);
                    }
                    $row['payload']['collaborators'] = array_values(array_diff($row['payload']['collaborators'] ?? [], [$subjectReference]));
                    $model = $row['payload']['configuration']['model'] ?? '';
                    $row['payload']['sources'] = []; $row['payload']['configuration'] = ['provider' => \AgentWork\Domain\Provider::mission($row), 'model' => $model, 'instructions' => '', 'sources' => [], 'tools' => [], 'connections' => []];
                    foreach (['input_files', 'context', 'prepared_context', 'resume_context', 'cost_evidence'] as $field) { unset($row['payload'][$field]); }
                    $row['payload']['prompt'] = $this->text('Mission archived after a participant was erased');
                    $row['payload']['session_id'] = null; $row['payload']['session_creation_started'] = false;
                    unset($row['payload']['attempt_id']);
                    $row['payload']['privacy_status'] = 'review_required'; $row['payload']['cleanup_status'] = 'done';
                    $row['payload']['privacy_review_required'] = true; $row['payload']['execution_status'] = 'cancelled';
                    foreach ($this->store->all('run', $row['workspace_id'], $row['id']) as $run) { $run['status'] = 'done'; $this->store->save($run); }
                    $this->store->releaseSessionSlot($row);
                    $this->db->delete('agent_work_event', ['mission_id' => $row['id']]);
                    $this->store->save($row);
                    $this->db->delete('agent_work_dependency', ['mission_id' => $row['id'], 'target_type' => 'user', 'target_id' => $subjectReference]);
                    continue;
                }
                (new \AgentWork\Application\MissionAccountingArchive($this->store))->preserve($row);
                $this->db->delete('agent_work_record', ['parent_id' => $row['id']]);
                $this->db->delete('agent_work_event', ['mission_id' => $row['id']]);
                $this->store->delete($row['id']);
            } finally {
                foreach ($leases as $id => $lease) { $this->store->release($id, $lease); }
                $this->store->release($row['id'], $token);
            }
        }
        foreach ($this->store->owned($subjectReference) as $row) {
            if ($row['kind'] === 'retention_policy' && $row['status'] === 'published') {
                // Numeric policy snapshots remain authoritative after their author leaves.
                $this->db->update('agent_work_record', ['owner_id' => \AgentWork\Application\MissionAccountingArchive::OWNER], ['id' => $row['id']]);
                continue;
            }
            if (in_array($row['kind'], ['credit_correction', 'retention_adoption', 'operation_review'], true)) {
                $row['payload'] = array_intersect_key($row['payload'], array_flip(['mission_reference', 'previous_correction_id', 'attribution', 'settled_customer_credits', 'corrected_provider_credits', 'refunded_credits', 'total_refunded_credits', 'absorbed_credits', 'operation_id', 'outcome', 'credits', 'previous_policy', 'published_version']));
                $row['payload']['personal_evidence_erased'] = true;
                $this->store->save($row);
                $this->db->update('agent_work_record', ['owner_id' => \AgentWork\Application\MissionAccountingArchive::OWNER], ['id' => $row['id']]);
                continue;
            }
            $this->store->delete($row['id']);
        }
    }
}
