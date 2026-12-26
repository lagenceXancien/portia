<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Infrastructure\FileService;
use Shared\Domain\ValueObjects\Id;

/** File identifiers are persisted before library removal, so failed storage deletion can resume. */
final class MissionDocumentCleanup
{
    public function __construct(private MissionStore $store, private EntityManagerInterface $em, private LibraryItemRepositoryInterface $library, private FileService $files, private MissionPrivacyGuard $guard) {}
    public function dispatch(): void
    {
        foreach ($this->store->due('privacy_document_delete', 20) as $job) {
            $lease = $this->store->claim($job['id'], 120); if (!$lease) { continue; }
            try {
                $this->guard->assert($job['payload']['subject_digests']);
                if (time() < ($job['payload']['not_before'] ?? 0)) { throw new MissionException('retention_minimum_not_reached:deliverables'); }
                $document = $this->em->find(DocumentEntity::class, new Id($job['payload']['document_id']));
                if (!$document && !isset($job['payload']['provenance_status']) && empty($job['payload']['files']) && empty($job['payload']['pending_objects'])) {
                    throw new MissionException('privacy_orphan_provenance_review_required');
                }
                if ($document) {
                    $this->store->transaction(function () use (&$job, $document) {
                        \Shared\Infrastructure\Persistence\ManagedEntityRefresh::refresh($this->em, $document, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                        if (time() < $this->guard->documentNotBefore($document)) { throw new MissionException('retention_minimum_not_reached:deliverables'); }
                        if ((string) $document->getWorkspace()->getId() !== $job['workspace_id'] || $document->missionShareFingerprint() !== $job['payload']['fingerprint'] || $document->getMeta('agent_privacy_delete') !== $job['id']) { throw new MissionException('privacy_review_stale'); }
                        $job['payload']['files'] = [
                            ...array_map(static fn ($file) => (string) $file->getId(), [...$document->getFiles()]),
                            ...array_keys($document->getFormerFiles()),
                        ];
                        $job['payload']['provenance_status'] = 'verified';
                        $job = $this->store->save($job);
                        $this->library->remove($document); $this->em->flush();
                    });
                }
                foreach ($job['payload']['files'] ?? [] as $id) {
                    $this->guard->assert($job['payload']['subject_digests']);
                    if (isset($job['payload']['pending_objects'][$id])) { continue; }
                    $this->store->transaction(function () use ($id, &$job): void {
                        $file = $this->em->find(FileEntity::class, new Id($id));
                        if (!$file) { return; }
                        $this->em->lock($file, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                        if ($this->referenced($id)) { throw new MissionException('privacy_file_still_referenced'); }
                        $storage = $file->getStorage()->value; $path = $file->getObjectKey()->value;
                        $others = $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM file WHERE storage = ? AND object_key = ?', [$storage, $path]);
                        if ((int) $others !== 1) { throw new MissionException('privacy_shared_object_review_required'); }
                        $job['payload']['pending_objects'][$id] = ['storage' => $storage, 'path' => $path];
                        $job = $this->store->save($job);
                        // Commit the tombstone before removing bytes. New FK references
                        // then fail, and a crash leaves a durable object-deletion job.
                        $this->em->remove($file); $this->em->flush();
                    });
                }
                foreach ($job['payload']['pending_objects'] ?? [] as $id => $object) {
                    $this->guard->assert($job['payload']['subject_digests']);
                    $this->files->deleteRecordedObject($object['storage'], $object['path']);
                    unset($job['payload']['pending_objects'][$id]);
                    $job['payload']['files'] = array_values(array_diff($job['payload']['files'], [$id]));
                    $job = $this->store->save($job);
                }
                $job['status'] = 'done'; unset($job['payload']['error']); $this->store->save($job);
            } catch (\Throwable $error) {
                $job = $this->store->get($job['id']);
                $job['payload']['error'] = $error instanceof MissionException ? $error->reason : 'document_cleanup_unavailable';
                if ($error instanceof MissionException && $error->reason === 'privacy_review_stale') { $job['status'] = 'superseded'; }
                if ($error instanceof MissionException && $error->reason === 'privacy_orphan_provenance_review_required') { $job['status'] = 'blocked'; }
                $job['next_at'] = time() + 300; $this->store->save($job);
            } finally { $this->store->release($job['id'], $lease); }
        }
    }
    private function referenced(string $id): bool
    {
        $db = $this->em->getConnection(); $bytes = (new Id($id))->getValue()->getBytes();
        foreach ($db->createSchemaManager()->listTables() as $table) {
            foreach ($table->getForeignKeys() as $foreign) {
                if ($foreign->getForeignTableName() !== 'file' || $foreign->getForeignColumns() !== ['id']) { continue; }
                $column = $foreign->getLocalColumns()[0];
                $lock = $db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform ? '' : ' FOR UPDATE';
                if ($db->fetchOne('SELECT 1 FROM ' . $db->quoteIdentifier($table->getName()) . ' WHERE ' . $db->quoteIdentifier($column) . ' = ? LIMIT 1' . $lock, [$bytes], [ParameterType::BINARY])) { return true; }
            }
        }
        return false;
    }
}
