<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\Visibility;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use Workspace\Domain\Entities\WorkspaceEntity;
use Presentation\AccessControls\{LibraryItemAccessControl, Permission};

final class MissionPrivacyReviews
{
    public function __construct(private MissionStore $store, private EntityManagerInterface $em, private MissionPrivacyGuard $guard, private MissionMembership $membership, private LibraryItemAccessControl $libraryAccess) {}
    public function replacements(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->owner($workspace, $user);
        $result = [];
        foreach ($this->em->getRepository(DocumentEntity::class)->findBy(['workspace' => $workspace]) as $document) {
            if ($document->hasMeta('agent_privacy_review') || !$this->libraryAccess->isGranted(Permission::LIBRARY_ITEM_READ, $user, $document)) { continue; }
            $result[] = $this->view($document);
        }
        return $result;
    }
    public function list(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->owner($workspace, $user);
        $result = [];
        foreach ($this->em->getRepository(DocumentEntity::class)->findBy(['workspace' => $workspace]) as $document) {
            if (!$document->hasMeta('agent_privacy_review')) { continue; }
            $result[] = $this->view($document);
        }
        return $result;
    }
    public function view(DocumentEntity $document): array
    {
        return ['document_id' => (string) $document->getId(), 'title' => $document->getTitle()->value,
            'fingerprint' => $document->missionShareFingerprint(), 'text' => $document->getContent()->value,
            'review_file_url' => $document->getAttachment() ? '/api/missions/privacy/' . $document->getId() . '/file?fingerprint=' . $document->missionShareFingerprint() : null,
            'library_file_url' => $document->getAttachment() ? '/api/library/documents/' . $document->getId() . '/files/' . $document->getAttachment()->getId() . '/content' : null,
            'reviews' => array_map(fn ($r) => ['id' => $r['id'], 'status' => $r['status'], 'payload' => $r['payload']], iterator_to_array($this->store->all('privacy_review', (string) $document->getWorkspace()->getId(), (string) $document->getId()), false))];
    }
    public function documentForReview(WorkspaceEntity $workspace, UserEntity $user, string $id, string $fingerprint): DocumentEntity
    {
        $this->owner($workspace, $user);
        $document = $this->document($id, (string) $workspace->getId());
        if (!$document->hasMeta('agent_privacy_review') || $document->missionShareFingerprint() !== $fingerprint || !$document->getAttachment()) { throw new MissionException('privacy_review_stale'); }
        return $document;
    }
    public function pending(UserEntity $user): array
    {
        // The documents under review are the users' content (admin roles, lot 4).
        if (!$user->canAdmin(AdminPermission::CONTENT_BYPASS)) {
            throw new MissionException('platform_administrator_required', 403);
        }
        $result = [];
        foreach ($this->em->getConnection()->fetchFirstColumn("SELECT id FROM agent_work_record WHERE kind = 'privacy_review' AND status = 'awaiting_platform' ORDER BY created_at, id LIMIT 100") as $id) {
            $review = $this->store->get($id);
            $document = $this->em->find(DocumentEntity::class, new Id($review['payload']['document_id']));
            if (!$document) { continue; }
            $replacement = !empty($review['payload']['replacement_id']) ? $this->em->find(DocumentEntity::class, new Id($review['payload']['replacement_id'])) : null;
            $result[] = ['id' => $id, 'workspace_id' => $review['workspace_id'], 'document' => $this->view($document),
                'replacement' => $replacement ? $this->view($replacement) : null,
                'opinion' => $review['payload'], 'stale' => $document->missionShareFingerprint() !== $review['payload']['fingerprint']
                    || ($review['payload']['decision'] === 'replace' && (!$replacement || $replacement->missionShareFingerprint() !== $review['payload']['replacement_fingerprint']))];
        }
        return $result;
    }
    public function cleanupIssues(UserEntity $user): array
    {
        if (!$user->canAdmin(AdminPermission::AGENTS_VIEW)) {
            throw new MissionException('platform_administrator_required', 403);
        }
        $result = [];
        foreach ($this->em->getConnection()->fetchFirstColumn("SELECT id FROM agent_work_record WHERE kind IN ('cleanup','privacy_document_delete','retention','accounting_retention') AND status IN ('pending','active','blocked') ORDER BY updated_at, id LIMIT 100") as $id) {
            $row = $this->store->get($id);
            $result[] = ['id' => $id, 'kind' => $row['kind'], 'status' => $row['status'], 'category' => $row['payload']['category'] ?? null,
                'reason' => $row['payload']['error'] ?? null, 'resource_id' => $row['parent_id'], 'next_at' => $row['next_at'],
                'review_required' => ($row['payload']['error'] ?? '') === 'privacy_orphan_provenance_review_required',
                'retryable' => !in_array($row['kind'], ['retention', 'accounting_retention'], true)
                    && ($row['payload']['error'] ?? '') !== 'privacy_orphan_provenance_review_required'];
        }
        return $result;
    }
    public function retryCleanup(UserEntity $user, string $id, string $key): array
    {
        if (!$user->canAdmin(AdminPermission::AGENTS_MANAGE)) {
            throw new MissionException('platform_administrator_required', 403);
        }
        return $this->store->transaction(function () use ($user, $id, $key) {
            $job = $this->store->get($id);
            if (!in_array($job['kind'], ['cleanup', 'privacy_document_delete'], true)) { throw new MissionException('cleanup_job_not_found', 404); }
            $command = $this->store->create('privacy_retry', $job['workspace_id'], (string) $user->getId(), $user->getId() . ':' . $key, ['job_id' => $id], $job['parent_id']);
            if ($command['payload']['job_id'] !== $id) { throw new MissionException('idempotency_payload_mismatch'); }
            if ($command['status'] === 'done') { return ['status' => 'accepted']; }
            if (in_array($job['status'], ['pending', 'blocked'], true)) { $job['status'] = 'pending'; $job['next_at'] = 0; $this->store->save($job); }
            $command['status'] = 'done'; $this->store->save($command); return ['status' => 'accepted'];
        });
    }
    public function opinion(WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $this->owner($workspace, $user);
        return $this->store->transaction(function () use ($workspace, $user, $input, $key) {
            $document = $this->document((string) ($input['document_id'] ?? ''), (string) $workspace->getId());
            $this->em->refresh($document, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $fingerprint = MissionStore::fingerprint($input);
            $existing = $this->store->byKey('privacy_review', (string) $workspace->getId(), $user->getId() . ':' . $key);
            if ($existing) {
                if (($existing['payload']['request_fingerprint'] ?? null) !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
                return $existing;
            }
            if (!$document->hasMeta('agent_privacy_review') || ($input['fingerprint'] ?? '') !== $document->missionShareFingerprint()) { throw new MissionException('privacy_review_stale'); }
            if (!in_array($input['decision'] ?? '', ['keep', 'replace', 'delete'], true) || trim((string) ($input['reason'] ?? '')) === '') { throw new MissionException('privacy_opinion_required', 422); }
            $replacement = null;
            if ($input['decision'] === 'replace') {
                $replacement = $this->document((string) ($input['replacement_id'] ?? ''), (string) $workspace->getId());
                if ($replacement->hasMeta('agent_privacy_review') || !$this->libraryAccess->isGranted(Permission::LIBRARY_ITEM_READ, $user, $replacement)) { throw new MissionException('privacy_document_not_found', 404); }
                if ($replacement === $document || ($input['replacement_fingerprint'] ?? '') !== $replacement->missionShareFingerprint()) { throw new MissionException('privacy_replacement_review_required'); }
            }
            return $this->store->create('privacy_review', (string) $workspace->getId(), (string) $user->getId(), $user->getId() . ':' . $key, [
                'document_id' => (string) $document->getId(), 'fingerprint' => $document->missionShareFingerprint(),
                'decision' => $input['decision'], 'reason' => mb_substr($input['reason'], 0, 2000),
                'replacement_id' => $replacement ? (string) $replacement->getId() : null,
                'replacement_fingerprint' => $replacement?->missionShareFingerprint(),
                'request_fingerprint' => $fingerprint, 'subject_digests' => $this->guard->documentSubjects($document), 'retention_job' => $document->getMeta('agent_privacy_review')['retention_job'] ?? null,
            ], (string) $document->getId(), 'awaiting_platform');
        });
    }
    public function decide(UserEntity $user, array $input, string $key): array
    {
        if (!$user->canAdmin(AdminPermission::CONTENT_BYPASS)) {
            throw new MissionException('platform_administrator_required', 403);
        }
        return $this->store->transaction(function () use ($user, $input, $key) {
            $review = $this->store->get((string) ($input['review_id'] ?? ''));
            if ($review['kind'] !== 'privacy_review') { throw new MissionException('privacy_review_not_found', 404); }
            $existing = $this->store->byKey('privacy_decision', $review['workspace_id'], $user->getId() . ':' . $key);
            if ($existing) {
                if (($existing['payload']['request_fingerprint'] ?? null) !== MissionStore::fingerprint($input)) { throw new MissionException('idempotency_payload_mismatch'); }
                return $existing;
            }
            if ($review['status'] !== 'awaiting_platform' || trim((string) ($input['reason'] ?? '')) === '') { throw new MissionException('privacy_platform_decision_required'); }
            $document = $this->document($review['payload']['document_id'], $review['workspace_id']);
            $this->em->refresh($document, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            if (!$document->hasMeta('agent_privacy_review') || $document->missionShareFingerprint() !== $review['payload']['fingerprint']) { throw new MissionException('privacy_review_stale'); }
            $review['status'] = ($input['approve'] ?? false) === true ? 'approved' : 'rejected';
            $this->store->save($review);
            $decision = $this->store->create('privacy_decision', $review['workspace_id'], (string) $user->getId(), $user->getId() . ':' . $key,
                ['review_id' => $review['id'], 'request_fingerprint' => MissionStore::fingerprint($input), 'reason' => mb_substr($input['reason'], 0, 2000), 'fingerprint' => $review['payload']['fingerprint'], 'subject_digests' => $review['payload']['subject_digests']], $document->getId()->__toString(), $review['status']);
            if ($review['status'] === 'rejected') { return $decision; }
            $action = $review['payload']['decision'];
            $replacement = null;
            if ($action === 'replace') {
                $replacement = $this->document($review['payload']['replacement_id'], $review['workspace_id']);
                $this->em->refresh($replacement, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                if ($replacement->missionShareFingerprint() !== $review['payload']['replacement_fingerprint']) { throw new MissionException('privacy_review_stale'); }
            }
            if ($action === 'keep' || $replacement) {
                $kept = $replacement ?? $document;
                $kept->removeMeta('agent_privacy_review'); $kept->removeMeta('agent_share_validation'); $kept->removeMeta('agent_privacy_delete');
                $kept->setVisibility(Visibility::PRIVATE);
                $kept->addMeta('agent_privacy_decision', ['decision_id' => $decision['id'], 'fingerprint' => $kept->missionShareFingerprint(), 'subject_digests' => $review['payload']['subject_digests'], 'retention_job' => $review['payload']['retention_job'] ?? null]);
            }
            if ($replacement) {
                foreach ($this->store->all('artifact', $review['workspace_id']) as $artifact) {
                    if (($artifact['payload']['document_id'] ?? '') !== (string) $document->getId()) { continue; }
                    $artifact['payload']['document_id'] = (string) $replacement->getId(); $artifact['payload']['validated_share'] = false;
                    // Never keep a download URL or file reference pointing at the
                    // restricted original after approving a corrected replacement.
                    foreach (['url', 'file_id', 'object_key', 'size_bytes', 'path', 'sha256'] as $field) { unset($artifact['payload'][$field]); }
                    $artifact['payload']['path'] = $replacement->getTitle()->value;
                    $artifact['payload']['sha256'] = hash('sha256', (string) $replacement->getContent()->value);
                    if ($file = $replacement->getAttachment()) {
                        $artifact['payload']['file_id'] = (string) $file->getId();
                        $artifact['payload']['size_bytes'] = $file->getSize()->value;
                        $artifact['payload']['url'] = '/api/library/documents/' . $replacement->getId() . '/files/' . $file->getId() . '/content';
                        // The document version identifies the reviewed file; do not
                        // label a hash of the text description as the binary hash.
                        unset($artifact['payload']['sha256']);
                    }
                    $replacement->addMeta('agent_mission_id', $artifact['parent_id']); $this->store->save($artifact);
                }
            }
            if ($action !== 'keep') {
                $this->guard->assert($review['payload']['subject_digests']);
                $notBefore = $this->guard->documentNotBefore($document);
                if (time() < $notBefore) { throw new MissionException('retention_minimum_not_reached:deliverables'); }
                $job = $this->store->create('privacy_document_delete', $review['workspace_id'], MissionAccountingArchive::OWNER, $decision['id'],
                    ['document_id' => (string) $document->getId(), 'fingerprint' => $document->missionShareFingerprint(),
                        'subject_digests' => $review['payload']['subject_digests'], 'not_before' => $notBefore,
                        'files' => array_map(fn ($file) => (string) $file->getId(), iterator_to_array($document->getFiles(), false)),
                        'provenance_status' => 'verified'], (string) $document->getId());
                $document->addMeta('agent_privacy_delete', $job['id']);
            }
            $this->em->flush();
            return $decision;
        });
    }
    private function document(string $id, string $workspace): DocumentEntity
    {
        if (!\Ramsey\Uuid\Uuid::isValid($id)) { throw new MissionException('privacy_document_not_found', 404); }
        $document = $this->em->find(DocumentEntity::class, new Id($id));
        if (!$document || (string) $document->getWorkspace()->getId() !== $workspace) { throw new MissionException('privacy_document_not_found', 404); }
        return $document;
    }
    private function owner(WorkspaceEntity $workspace, UserEntity $user): void
    {
        $this->membership->assert($workspace, $user);
        if (!$workspace->getOwner()->getId()->equals($user->getId())) { throw new MissionException('workspace_owner_required', 403); }
    }
}
