<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Microsoft\Domain\ValueObjects\SharePointProvenanceState;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Contracts\RagFileUpsert;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagClassification;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Rag\Domain\ValueObjects\RagOperationStatus;
use Rag\Domain\ValueObjects\RagOperationType;
use Rag\Domain\ValueObjects\RagProvider;
use Rag\Infrastructure\Pinecone\PineconeClientException;
use Rag\Infrastructure\Pinecone\PineconeUnknownOutcomeException;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Throwable;

final readonly class ManagedRagIngestionService
{
    private const NATIVE_EXTENSIONS = ['txt', 'pdf', 'docx', 'json', 'md'];

    public function __construct(
        private ManagedRagProviderInterface $provider,
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private RagAssistantBindingRepositoryInterface $assistants,
        private RagRemoteDocumentRepositoryInterface $documents,
        private RagRemoteOperationRepositoryInterface $operations,
        private OpaqueRagReferenceService $references,
        private EntityManagerInterface $em,
        private SafeFileRemover $files = new SafeFileRemover(),
    ) {
    }

    public function ingest(
        SharePointDocumentProvenanceEntity $provenance,
        string $privatePath,
        string $sourceName,
        string $extractedText,
        RagClassification $classification = RagClassification::INTERNAL,
        bool $force = false,
    ): ?RagRemoteDocumentEntity {
        if ($this->em->contains($provenance)) {
            $this->em->refresh($provenance);
        }
        if ($provenance->getState() !== SharePointProvenanceState::CURRENT) {
            throw new PineconeClientException('PINECONE_SOURCE_INVALIDATED');
        }
        $workspace = $provenance->getWorkspace();
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if (!$this->references->globallyEnabled() || $connection === null || !$connection->isEnabled()) {
            return null;
        }
        if (in_array($classification, [RagClassification::CONFIDENTIAL, RagClassification::CRITICAL], true)) {
            throw new PineconeClientException('PINECONE_CLASSIFICATION_HOLD');
        }

        $assistant = $this->assistant($provenance, $connection->getRegion());
        $binding = $provenance->getBinding();
        $document = $this->documents->findForWorkspaceItem(
            $workspace->getId(),
            $binding->getId(),
            $provenance->getItemId(),
        );
        if (
            !$force
            && $document !== null
            && hash_equals($document->getContentHash(), $provenance->getContentHash())
            && $document->getEtag() === $provenance->getEtag()
            && $document->getVersion() === $provenance->getSourceVersion()
            && $document->getClassification() === $classification
            && $document->getAclVersion() === $workspace->getAuthzVersion()
            && in_array($document->getStatus(), [
                RagDocumentStatus::PENDING,
                RagDocumentStatus::INDEXING,
                RagDocumentStatus::READY,
                RagDocumentStatus::UNKNOWN_OUTCOME,
            ], true)
        ) {
            return $document;
        }
        $providerFileId = $document?->getProviderFileId()
            ?? 'avw_' . $this->references->reference(
                'file',
                implode(':', [
                    (string) $workspace->getId(),
                    (string) $binding->getId(),
                    $provenance->getItemId(),
                ]),
            );
        $newLifecycle = $document !== null && in_array($document->getStatus(), [
            RagDocumentStatus::STALE,
            RagDocumentStatus::DELETED,
            RagDocumentStatus::DELETING,
            RagDocumentStatus::FAILED,
        ], true);
        if ($document === null) {
            $document = new RagRemoteDocumentEntity(
                $assistant,
                $provenance,
                $providerFileId,
                $binding->getSite()->getConnection()->getTenantId()->value,
                $binding->getSite()->getSiteId(),
                $binding->getDrive()->getDriveId(),
                $classification,
            );
            $this->documents->add($document);
        } else {
            $document->replaceSource($provenance, $classification);
        }

        // An explicit reindex is a deliberate new upload of the same local
        // source. It must not be short-circuited by a previously completed
        // idempotency key, while ordinary retries keep their stable key.
        $reindexMarker = $force || $newLifecycle ? $document->getUpdatedAt()->format('Y-m-d\\TH:i:s.uP') : '';
        $idempotencyKey = 'pc-upsert:' . hash('sha256', implode(':', [
            (string) $workspace->getId(),
            $providerFileId,
            $provenance->getContentHash(),
            (string) $provenance->getEtag(),
            (string) $provenance->getSourceVersion(),
            (string) $workspace->getAuthzVersion(),
            $this->references->generation(),
            $classification->value,
            $reindexMarker,
        ]));
        $existing = $this->operations->findForWorkspaceAndIdempotency($workspace->getId(), $idempotencyKey);
        if ($existing !== null) {
            if ($existing->getStatus() !== RagOperationStatus::FAILED) {
                return $document;
            }
            $existing->retry();
            $operation = $existing;
        } else {
            $operation = new RagRemoteOperationEntity(
                $assistant,
                RagOperationType::UPSERT_FILE,
                $idempotencyKey,
                $document,
            );
            $this->operations->add($operation);
        }
        $this->em->flush();

        $uploadPath = $privatePath;
        $temporary = false;
        try {
            [$uploadPath, $safeFilename, $temporary] = $this->uploadArtifact(
                $privatePath,
                $sourceName,
                $extractedText,
                $providerFileId,
            );
            if (!$this->refreshOperation($operation)) {
                return $document;
            }
            $result = $this->provider->upsertFile(
                $workspace->getId(),
                $this->reference($assistant),
                new RagFileUpsert(
                    $providerFileId,
                    $uploadPath,
                    $safeFilename,
                    $this->metadata($provenance, $classification),
                    $idempotencyKey,
                ),
            );
            if (!$this->refreshOperation($operation)) {
                return $document;
            }
            $operation->markProcessing($result->operationId);
            $document->beginIndexing();
            if ($result->status === RagOperationStatus::COMPLETED->value) {
                $operation->complete($result->ingestionUnits === null ? null : (int) ceil($result->ingestionUnits));
                // A completed file operation also proves that the Assistant
                // accepts traffic after asynchronous Assistant creation.
                $assistant->markReady();
            }
        } catch (PineconeUnknownOutcomeException) {
            if ($this->refreshOperation($operation)) {
                $operation->markUnknownOutcome();
                $document->markUnknownOutcome();
            }
        } catch (PineconeClientException $error) {
            if ($this->refreshOperation($operation)) {
                $operation->fail($error->safeCode);
                $document->fail($error->safeCode);
            }
        } finally {
            if ($temporary && is_file($uploadPath)) {
                $this->files->removeFile($uploadPath, FileRemovalPurpose::TEMPORARY);
            }
            $this->em->flush();
        }

        return $document;
    }

    /**
     * @param bool $deferred record the delete intent only; the reconciliation
     *  worker sends it. Removing a whole source no longer waits on one
     *  provider call per document inside the HTTP request.
     */
    public function remove(SharePointDocumentProvenanceEntity $provenance, bool $deferred = false): void
    {
        $document = $this->documents->findForWorkspaceItem(
            $provenance->getWorkspace()->getId(),
            $provenance->getBinding()->getId(),
            $provenance->getItemId(),
        );
        if ($document !== null) {
            $this->removeDocument($document, $deferred);
        }
    }

    /**
     * Files whose binding was withdrawn by any path (source removed, site
     * disconnected, folder unbound) used to stay at the provider for good.
     */
    public function removeWithdrawn(int $limit = 50): int
    {
        $count = 0;
        foreach ($this->documents->listHeldForWithdrawnBindings($limit) as $document) {
            $this->removeDocument($document, true);
            $count++;
        }

        return $count;
    }

    public function removeDocument(RagRemoteDocumentEntity $document, bool $deferred = false): void
    {
        $workspace = $document->getWorkspace();
        if (in_array($document->getStatus(), [RagDocumentStatus::DELETED, RagDocumentStatus::DELETING], true)) {
            return;
        }
        // Each explicit lifecycle gets a distinct operation: deleting a file,
        // reindexing it and deleting it again must perform two remote deletes.
        $key = 'pc-delete:' . hash('sha256', (string) $document->getId() . ':' . $document->getUpdatedAt()->format('U.u'));
        $operation = $this->operations->findForWorkspaceAndIdempotency($workspace->getId(), $key);
        if ($operation !== null) {
            if ($operation->getStatus() !== RagOperationStatus::FAILED) {
                return;
            }
            $operation->retry();
        } else {
            $operation = new RagRemoteOperationEntity(
                $document->getAssistant(),
                RagOperationType::DELETE_FILE,
                $key,
                $document,
            );
            $this->operations->add($operation);
        }
        $document->markDeleting();
        if ($deferred || !$this->references->globallyEnabled()) {
            // Honor the global network cutoff, but retain the deletion intent
            // durably and exclude the source from retrieval immediately.
            $operation->scheduleRetry(new \DateTimeImmutable(), 'PINECONE_DELETE_DEFERRED');
            $this->em->flush();
            return;
        }
        $this->em->flush();
        try {
            $result = $this->provider->deleteFile(
                $workspace->getId(),
                $this->reference($document->getAssistant()),
                $document->getProviderFileId(),
            );
            if (!$this->refreshOperation($operation)) {
                return;
            }
            $operation->markProcessing($result->operationId);
            if ($result->status === RagOperationStatus::COMPLETED->value) {
                $operation->complete();
            }
        } catch (PineconeUnknownOutcomeException) {
            if ($this->refreshOperation($operation)) {
                $operation->markUnknownOutcome();
                $document->markUnknownOutcome();
            }
        } catch (PineconeClientException $error) {
            if (!$this->refreshOperation($operation)) {
                return;
            }
            if ($error->safeCode === 'PINECONE_NOT_FOUND') {
                $operation->complete();
            } else {
                // Keep the intent: the reconciliation worker replays it. Failing
                // it here left the file at the provider forever.
                $operation->scheduleRetry(new \DateTimeImmutable('+30 seconds'), $error->safeCode);
            }
        } finally {
            $this->em->flush();
        }
    }

    /**
     * Withdraw only the authority created by a cancelled/superseded import.
     * Never DELETE the shared provider file id here: a newer upload can already
     * own that id. Remote cleanup requires a separately authorized lifecycle.
     */
    public function invalidateProvenance(SharePointDocumentProvenanceEntity $provenance): void
    {
        $this->em->wrapInTransaction(function () use ($provenance): void {
            if ($this->em->contains($provenance)) {
                $this->em->refresh($provenance, LockMode::PESSIMISTIC_WRITE);
            }
            $provenance->markLocalDeleted();
            $document = $this->documents->findForProvenance($provenance->getWorkspace()->getId(), $provenance->getId());
            if ($document === null) {
                return;
            }
            if ($this->em->contains($document)) {
                $this->em->refresh($document, LockMode::PESSIMISTIC_WRITE);
            }
            // The row may have been replaced since the repository selected it.
            // The lock and second provenance comparison protect its new owner.
            if ($document->getProvenance()->getId()->equals($provenance->getId())) {
                $document->markStale();
            }
        });
    }

    /** Reloads authority that another worker may change during provider I/O.
     * @phpstan-impure
     */
    private function refreshOperation(RagRemoteOperationEntity $operation): bool
    {
        // A worker or a later HTTP request may have changed this document
        // while the provider call was in flight. Reload the persisted fence.
        if ($this->em->contains($operation)) {
            $this->em->refresh($operation);
        }
        $document = $operation->getDocument();
        if ($document !== null && $this->em->contains($document)) {
            $this->em->refresh($document);
        }
        if (in_array($operation->getStatus(), [RagOperationStatus::COMPLETED, RagOperationStatus::FAILED], true)) {
            return false;
        }
        if (!$operation->controlsDocument()) {
            $operation->fail('PINECONE_OPERATION_SUPERSEDED');
            return false;
        }
        if ($operation->getType() === RagOperationType::UPSERT_FILE && $document !== null) {
            $provenance = $document->getProvenance();
            if ($this->em->contains($provenance)) {
                $this->em->refresh($provenance);
            }
            if ($provenance->getState() !== SharePointProvenanceState::CURRENT) {
                $document->markStale();
                $operation->fail('PINECONE_SOURCE_INVALIDATED');
                return false;
            }
        }
        return true;
    }

    public function markStale(SharePointDocumentProvenanceEntity $provenance): void
    {
        $document = $this->documents->findForWorkspaceItem(
            $provenance->getWorkspace()->getId(),
            $provenance->getBinding()->getId(),
            $provenance->getItemId(),
        );
        if ($document !== null) {
            $document->markStale();
            $this->em->flush();
        }
    }

    private function assistant(
        SharePointDocumentProvenanceEntity $provenance,
        string $region,
    ): RagAssistantBindingEntity {
        $workspace = $provenance->getWorkspace();
        $assistant = $this->assistants->findForWorkspace($workspace->getId());
        if ($assistant !== null) {
            return $assistant;
        }
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if ($connection === null) {
            throw new PineconeClientException('PINECONE_DISABLED');
        }
        $opaqueName = 'avw-' . $this->references->reference('assistant', (string) $workspace->getId());
        $remote = $this->provider->ensureAssistant($workspace->getId(), $opaqueName, $region);
        $assistant = new RagAssistantBindingEntity($connection, $remote->remoteId, $remote->dataHost);
        if (strtolower($remote->status) === 'ready') {
            $assistant->markReady();
        }
        $this->assistants->add($assistant);
        $this->em->flush();

        return $assistant;
    }

    private function reference(RagAssistantBindingEntity $assistant): RagAssistantReference
    {
        return new RagAssistantReference(
            'pinecone',
            $assistant->getAssistantName(),
            $assistant->getDataHost(),
            $assistant->getRegion(),
            $assistant->getStatus()->value,
        );
    }

    /** @return array{0:string,1:string,2:bool} */
    private function uploadArtifact(
        string $privatePath,
        string $sourceName,
        string $extractedText,
        string $providerFileId,
    ): array {
        $extension = strtolower(pathinfo($sourceName, PATHINFO_EXTENSION));
        if (in_array($extension, self::NATIVE_EXTENSIONS, true)) {
            return [$privatePath, $providerFileId . '.' . $extension, false];
        }
        $temporary = $this->files->temporaryFile('avw-rag-');
        if ($temporary === false || file_put_contents($temporary, $extractedText, LOCK_EX) === false) {
            throw new PineconeClientException('PINECONE_CONVERSION_FAILED');
        }

        return [$temporary, $providerFileId . '.txt', true];
    }

    /** @return array<string,bool|float|int|string|list<string>> */
    private function metadata(
        SharePointDocumentProvenanceEntity $provenance,
        RagClassification $classification,
    ): array {
        $workspace = $provenance->getWorkspace();
        $binding = $provenance->getBinding();

        return [
            'workspace_ref' => $this->references->reference('workspace', (string) $workspace->getId()),
            'binding_ref' => $this->references->reference('binding', (string) $binding->getId()),
            'tenant_ref' => $this->references->reference(
                'tenant',
                $binding->getSite()->getConnection()->getTenantId()->value,
            ),
            'document_ref' => $this->references->reference(
                'document',
                implode(':', [(string) $workspace->getId(), (string) $binding->getId(), $provenance->getItemId()]),
            ),
            'version' => $provenance->getSourceVersion(),
            'acl_version' => $workspace->getAuthzVersion(),
            'classification' => $classification->value,
            'untrusted_external_content' => true,
        ];
    }
}
