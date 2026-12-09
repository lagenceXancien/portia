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
use Ai\Domain\Entities\TranscriptionEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
final class MissionSourceEvents
{
    public function __construct(private MissionStore $store, private RuntimeProfile $profile, private EntityManagerInterface $em) {}
    public function folderLink(WorkFolderLinkEntity $link): void
    {
        if ($link->getType()->value !== 'library_item') { return; }
        $folder = $link->getFolder();
        $document = $this->em->find(\Ai\Domain\Entities\AbstractLibraryItemEntity::class, $link->getResourceId());
        if (!$document || $document->hasMeta('agent_mission_id')) { return; }
        $this->documentAdded($folder, $document, (string) $link->getId());
    }

    /**
     * A document now in a folder (recette 08/12): a page created in it, by a person or an Agent through the
     * Portia gate, had no link and told nothing, so a process step waiting for that document waited for ever.
     */
    public function documentAdded(WorkFolderEntity $folder, \Ai\Domain\Entities\AbstractLibraryItemEntity $document, ?string $version = null, bool $byAgent = false): void
    {
        $source = ['type' => 'library_item', 'id' => (string) $document->getId()];
        $version ??= (string) $document->getId();
        // Written by an Agent: a process waiting for it hears it, a routine or a process start does not (no loop).
        $this->emit(RoutineEvents::FOLDER_DOCUMENT, $folder, $source, $version, [], $byAgent);
        // A transcript filed in a folder is also « a meeting transcribed » (trou n°12).
        if ($document instanceof TranscriptionEntity) {
            $this->emit(RoutineEvents::MEETING, $folder, $source, $version);
        }
    }

    /** A transcript kept in a folder's memory rather than linked (trou n°12). */
    public function meetingFiled(WorkFolderEntity $folder, TranscriptionEntity $transcript, string $version): void
    {
        $source = ['type' => 'library_item', 'id' => (string) $transcript->getId()];
        $this->emit(RoutineEvents::MEETING, $folder, $source, $version);
    }

    /** The client approved a presentation or asked for changes (trou n°12). */
    public function presentationReviewed(ClientPresentationEntity $presentation, string $status, string $message): void
    {
        $type = $status === ClientPresentationEntity::REVIEW_APPROVED
            ? RoutineEvents::APPROVED
            : RoutineEvents::CHANGES_REQUESTED;
        $folder = $presentation->getFolder();
        $source = ['type' => 'work_folder', 'id' => (string) $folder->getId()];
        $context = ['title' => $presentation->getTitle(), 'message' => mb_substr($message, 0, 2000)];
        $version = (string) $presentation->getId() . ':' . $status . ':' . time();
        $this->emit($type, $folder, $source, $version, $context);
    }

    /** A task marked done (trou n°12); reopened and done again, it counts again. */
    public function taskCompleted(WorkFolderTaskEntity $task): void
    {
        $source = ['type' => 'library_item', 'id' => (string) $task->getDocument()->getId()];
        $version = (string) $task->getId() . ':' . ($task->getCompletedAt()?->getTimestamp() ?? time());
        $context = ['title' => $task->getTitle()];
        $this->emit(RoutineEvents::TASK_COMPLETED, $task->getFolder(), $source, $version, $context);
    }

    /** A folder created inside another: the parent's routines hear it (trou n°12). */
    public function folderCreated(WorkFolderEntity $folder): void
    {
        $parent = $folder->getParent();
        if ($parent === null) {
            // A client created at the top has no routine to tell: a process may still start on it (07/11).
            $this->processEvent(RoutineEvents::FOLDER_CREATED, $folder, (string) $folder->getId(), 'top');

            return;
        }
        $source = ['type' => 'work_folder', 'id' => (string) $folder->getId()];
        $context = ['title' => $folder->getName()];
        // A project made in a team is « a project is created » for the team's routines; a folder inside a project
        // stays « a folder is created » (« Projets », 18/11).
        $type = $folder->isProjet() ? RoutineEvents::PROJECT_CREATED : RoutineEvents::FOLDER_CREATED;
        $this->emit($type, $parent, $source, (string) $folder->getId(), $context);
    }

    /**
     * One event, once: its folder and those above it, so a client's routine hears its projects (trou n°12).
     *
     * @param array{type:string,id:string} $source
     * @param array<string,string> $context
     */
    private function emit(
        string $type,
        WorkFolderEntity $folder,
        array $source,
        string $version,
        array $context = [],
        bool $triggered = false,
    ): void {
        // Kept even where Agents are off (27/10): a process's « Wait for an event » reads these too,
        // and waited for ever there. With no routine in such a workspace, an event starts nothing.
        $workspace = (string) $folder->getWorkspace()->getId();
        $folders = [(string) $folder->getId()];
        foreach ($folder->getAncestors() as $ancestor) {
            $folders[] = (string) $ancestor->getId();
        }
        $payload = [
            'type' => $type, 'folder_id' => (string) $folder->getId(), 'folders' => $folders,
            'source' => $source, 'version' => $version, 'context' => $context, 'triggered' => $triggered,
        ];
        $owner = (string) $folder->getWorkspace()->getOwner()->getId();
        try {
            $key = $type . ':' . $source['id'] . ':' . $version;
            $this->store->create('trigger_event', $workspace, $owner, $key, $payload);
        } catch (\Throwable $error) {
            // Telling the routines must never fail what the person just did.
            error_log('routine event ' . $type . ': ' . $error->getMessage());
        }
        // The processes that start alone (07/11) hear it on the folder it is about: the new one, when created.
        // They tell a project from a folder themselves (`folder_type`), so a project is « folder.created » to them.
        if ($triggered) {
            return;
        }
        $created = in_array($type, [RoutineEvents::FOLDER_CREATED, RoutineEvents::PROJECT_CREATED], true);
        $target = $created ? (string) $source['id'] : (string) $folder->getId();
        $this->processEvent($created ? RoutineEvents::FOLDER_CREATED : $type, $folder, $target, $version);
    }

    /** An event a process may start on (07/11), heard once by the processes of the workspace. */
    private function processEvent(string $type, WorkFolderEntity $folder, string $target, string $version): void
    {
        $heard = [RoutineEvents::FOLDER_CREATED, RoutineEvents::FOLDER_DOCUMENT, RoutineEvents::MEETING];
        if (!in_array($type, $heard, true)) {
            return;
        }
        $workspace = $folder->getWorkspace();
        try {
            $this->store->create(
                'process_event',
                (string) $workspace->getId(),
                (string) $workspace->getOwner()->getId(),
                $type . ':' . $target . ':' . $version,
                ['type' => $type, 'folder_id' => $target],
            );
        } catch (\Throwable $error) {
            error_log('process event ' . $type . ': ' . $error->getMessage());
        }
    }

    /** A folder as its binary id: passed as an entity it never matched, and nothing was caught up (27/10). */
    private static function bytes(WorkFolderEntity $folder): array
    {
        return [$folder->getId()->getValue()->getBytes(), \Doctrine\DBAL\ParameterType::BINARY];
    }

    /** Reconcile committed sources: recovers a crash between synchronization and delivery. */
    public function reconcile(): void
    {
        foreach ($this->profile->get('workspace_ids', []) as $ws) {
            if (!$this->profile->enabled($ws)) { continue; }
            foreach ($this->store->all('trigger', $ws) as $trigger) {
                // Un ancien déclencheur « event », ou une routine qui écoute son dossier.
                $folderId = MissionTriggers::folderOf($trigger);
                $added = MissionTriggers::listensTo($trigger, 'folder.document_added')
                    || in_array(RoutineEvents::MEETING, $trigger['payload']['events'] ?? [], true);
                $sharepoint = MissionTriggers::listensTo($trigger, 'sharepoint.document_ready');
                if ($trigger['status'] !== 'active' || $folderId === '' || (!$added && !$sharepoint)) { continue; }
                $folder = $this->em->find(WorkFolderEntity::class, new Id($folderId));
                if (!$folder || (string) $folder->getWorkspace()->getId() !== $ws) { continue; }
                $since = (new \DateTimeImmutable())->setTimestamp($trigger['created_at']);
                if ($added) {
                    $query = $this->em->createQuery(
                        'SELECT l FROM ' . WorkFolderLinkEntity::class
                        . ' l WHERE l.folder = :folder AND l.createdAt >= :since'
                    )->setParameter('folder', ...self::bytes($folder))->setParameter('since', $since);
                    foreach ($query->toIterable() as $link) { $this->folderLink($link); }
                }
                if ($sharepoint) {
                    $query = $this->em->createQuery(
                        'SELECT d FROM ' . RagRemoteDocumentEntity::class . ' d JOIN d.binding b'
                        . ' WHERE b.workFolder = :folder AND d.updatedAt >= :since AND d.status = :ready'
                    )->setParameter('folder', ...self::bytes($folder))->setParameter('since', $since)
                        ->setParameter('ready', \Rag\Domain\ValueObjects\RagDocumentStatus::READY->value);
                    foreach ($query->toIterable() as $document) {
                        if ($this->missionWrite($document, $ws)) { continue; }
                        $source = ['type' => 'rag_document', 'id' => (string) $document->getId()];
                        $this->emit('sharepoint.document_ready', $folder, $source, (string) $document->getVersion());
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
