<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
final class MissionSourceEvents
{
    public function __construct(private MissionStore $store, private RuntimeProfile $profile, private EntityManagerInterface $em) {}
    public function folderLink(WorkFolderLinkEntity $link): void
    {
        if ($link->getType()->value !== 'library_item') { return; }
        $folder = $link->getFolder(); $ws = (string) $folder->getWorkspace()->getId();
        if (!$this->profile->enabled($ws)) { return; }
        $document = $this->em->find(\Ai\Domain\Entities\AbstractLibraryItemEntity::class, $link->getResourceId());
        if (!$document || $document->hasMeta('agent_mission_id')) { return; }
        $this->emit($ws, (string) $folder->getWorkspace()->getOwner()->getId(), 'folder.document_added', (string) $folder->getId(),
            ['type' => 'library_item', 'id' => (string) $link->getResourceId()], (string) $link->getId());
    }
    private function emit(string $workspace, string $owner, string $type, string $folder, array $source, string $version): void
    {
        $this->store->create('trigger_event', $workspace, $owner, $type . ':' . $source['id'] . ':' . $version,
            ['type' => $type, 'folder_id' => $folder, 'source' => $source, 'version' => $version, 'triggered' => false]);
    }
    /** Reconcile committed sources: recovers a crash between synchronization and delivery. */
    public function reconcile(): void
    {
        foreach ($this->profile->get('workspace_ids', []) as $ws) {
            if (!$this->profile->enabled($ws)) { continue; }
            foreach ($this->store->all('trigger', $ws) as $trigger) {
                // Un ancien déclencheur « event », ou une routine qui écoute son dossier.
                $folderId = MissionTriggers::folderOf($trigger);
                $added = MissionTriggers::listensTo($trigger, 'folder.document_added');
                $sharepoint = MissionTriggers::listensTo($trigger, 'sharepoint.document_ready');
                if ($trigger['status'] !== 'active' || $folderId === '' || (!$added && !$sharepoint)) { continue; }
                $folder = $this->em->find(WorkFolderEntity::class, new Id($folderId));
                if (!$folder || (string) $folder->getWorkspace()->getId() !== $ws) { continue; }
                $since = (new \DateTimeImmutable())->setTimestamp($trigger['created_at']);
                if ($added) {
                    $query = $this->em->createQuery('SELECT l FROM ' . WorkFolderLinkEntity::class . ' l WHERE l.folder = :folder AND l.createdAt >= :since')->setParameter('folder', $folder)->setParameter('since', $since);
                    foreach ($query->toIterable() as $link) { $this->folderLink($link); }
                }
                if ($sharepoint) {
                    $query = $this->em->createQuery('SELECT d FROM ' . RagRemoteDocumentEntity::class . ' d JOIN d.binding b WHERE b.workFolder = :folder AND d.updatedAt >= :since AND d.status = :ready')->setParameter('folder', $folder)->setParameter('since', $since)->setParameter('ready', \Rag\Domain\ValueObjects\RagDocumentStatus::READY->value);
                    foreach ($query->toIterable() as $document) {
                        if ($this->missionWrite($document, $ws)) { continue; }
                        $this->emit($ws, $trigger['owner_id'], 'sharepoint.document_ready', (string) $folder->getId(), ['type' => 'rag_document', 'id' => (string) $document->getId()], (string) $document->getVersion());
                    }
                }
            }
        }
    }
    /** Uses the committed Microsoft result, including its exact version, even if the gateway acknowledgement was lost. */
    private function missionWrite(RagRemoteDocumentEntity $document, string $workspace): bool
    {
        $review = $this->store->byKey('source_review', $workspace, $document->getId() . ':' . $document->getVersion());
        if ($review && $review['status'] === 'done') { return $review['payload']['origin'] !== 'external'; }
        $writes = $this->em->getRepository(\Microsoft\Domain\Entities\SharePointWriteOperationEntity::class)->findBy([
            'binding' => $document->getBinding(), 'resultItemId' => $document->getItemId(),
            'state' => \Microsoft\Domain\ValueObjects\SharePointWriteState::SUCCEEDED,
        ]);
        foreach ($writes as $write) {
            try { $operation = $this->store->get($write->getIdempotencyKey(), $workspace); }
            catch (\AgentWork\Domain\MissionException $error) { if ($error->reason === 'mission_resource_not_found') continue; throw $error; }
            if ($operation['kind'] !== 'operation' || ($operation['payload']['arguments']['name'] ?? '') !== $write->getTargetName()) { continue; }
            if ($write->getResultEtag() === null || $document->getEtag() === null) {
                // An unversioned result must be checked explicitly; do not turn uncertainty into a new paid run.
                $this->store->create('source_review', $workspace, $operation['owner_id'], $document->getId() . ':' . $document->getVersion(),
                    ['document_id' => (string) $document->getId(), 'operation_id' => $operation['id'], 'reason' => 'sharepoint_origin_version_unknown'], $operation['parent_id'], 'blocked');
                return true;
            }
            if (hash_equals($write->getResultEtag(), $document->getEtag())) { return true; }
        }
        return false;
    }
}
