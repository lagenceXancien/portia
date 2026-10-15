<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Contracts\RagProviderOperation;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Rag\Domain\Entities\RagUsageMetricEntity;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagOperationStatus;
use Rag\Domain\ValueObjects\RagOperationType;
use Rag\Domain\ValueObjects\RagUsageKind;
use Rag\Infrastructure\Pinecone\PineconeClientException;

final readonly class ManagedRagReconciliationService
{
    private const MAX_WORKSPACES = 50;
    private const MAX_OPERATIONS_PER_WORKSPACE = 20;
    private const RETRY_SECONDS = 30;

    public function __construct(
        private ManagedRagProviderInterface $provider,
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private RagRemoteOperationRepositoryInterface $operations,
        private RagUsageMetricRepositoryInterface $usage,
        private OpaqueRagReferenceService $references,
        private EntityManagerInterface $em,
        private \Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface $cursors,
        private ?\Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface $assistants = null,
    ) {
    }

    public function reconcileAll(?DateTimeImmutable $now = null): int
    {
        if (!$this->isGloballyEnabled()) {
            return 0;
        }
        $now ??= new DateTimeImmutable();
        $processed = 0;
        $after = $this->cursors->after('rag_reconcile');
        $page = $this->connections->listEnabledAfter($after, self::MAX_WORKSPACES);
        if ($page === [] && $after !== null) {
            $page = $this->connections->listEnabledAfter(null, self::MAX_WORKSPACES);
        }
        // Persist the selected page before remote work. A failing connection
        // cannot keep every later page out of the next scheduler run.
        $this->cursors->advance('rag_reconcile', $page === [] ? null : $page[array_key_last($page)]->getId());
        foreach ($page as $connection) {
            if (!$connection->isEnabled()) {
                continue;
            }
            if (
                $connection->getStatus() === \Rag\Domain\ValueObjects\RagConnectionStatus::DEGRADED
                || $connection->getCircuitState() === \Rag\Domain\ValueObjects\RagCircuitState::OPEN
            ) {
                $this->probeConnection($connection);
            }
            $due = $this->operations->findDueForWorkspace(
                $connection->getWorkspace()->getId(),
                $now,
                self::MAX_OPERATIONS_PER_WORKSPACE,
            );
            foreach ($due as $operation) {
                $this->reconcile($operation, $now);
                if (++$processed >= self::MAX_WORKSPACES * self::MAX_OPERATIONS_PER_WORKSPACE) {
                    $this->em->flush();

                    return $processed;
                }
            }
            $this->em->flush();
        }

        return $processed;
    }

    /**
     * A degraded connection hides AX BRAIN and stops sync, so nothing else
     * calls Pinecone again and only a success can clear it: from 30/09 to
     * 02/10 a workspace stayed off for 38 h with a valid key. One cheap read
     * per scheduler pass lets it recover by itself; the admin can also run it
     * on demand (« Vérifier maintenant »).
     */
    public function probeConnection(\Rag\Domain\Entities\RagWorkspaceConnectionEntity $connection): void
    {
        $assistant = $this->assistants?->findForWorkspace($connection->getWorkspace()->getId());
        if ($assistant === null) {
            return;
        }
        try {
            $this->provider->listOperations(
                $connection->getWorkspace()->getId(),
                new RagAssistantReference(
                    'pinecone',
                    $assistant->getAssistantName(),
                    $assistant->getDataHost(),
                    $assistant->getRegion(),
                    $assistant->getStatus()->value,
                ),
                maxPages: 1,
                maxItems: 1,
            );
        } catch (\Throwable) {
            // Still unavailable: the circuit breaker recorded it, next pass retries.
        }
        $this->em->flush();
    }

    /**
     * Exposes only the effective on/off state required by the local worker.
     * It deliberately exposes neither credentials nor provider references.
     */
    public function isGloballyEnabled(): bool
    {
        return $this->references->globallyEnabled();
    }

    public function reconcile(RagRemoteOperationEntity $operation, ?DateTimeImmutable $now = null): void
    {
        if (!$this->isGloballyEnabled() || !$operation->getAssistant()->getConnection()->isEnabled()) {
            return;
        }
        $document = $operation->getDocument();
        if ($document !== null && $this->em->contains($document)) {
            $this->em->refresh($document);
        }
        if (in_array($operation->getStatus(), [RagOperationStatus::COMPLETED, RagOperationStatus::FAILED], true)) {
            // Repair legacy or interrupted writes whose operation is terminal
            // while its currently controlled document still says processing.
            // Never revive a stale/deleted document or touch a newer operation.
            if ($operation->controlsDocument() && in_array($document->getStatus(), [
                \Rag\Domain\ValueObjects\RagDocumentStatus::PENDING,
                \Rag\Domain\ValueObjects\RagDocumentStatus::INDEXING,
                \Rag\Domain\ValueObjects\RagDocumentStatus::UNKNOWN_OUTCOME,
                \Rag\Domain\ValueObjects\RagDocumentStatus::DELETING,
            ], true)) {
                if ($operation->getStatus() === RagOperationStatus::FAILED) {
                    $document->fail($operation->getErrorCode() ?? 'PINECONE_RECONCILE_UNRESOLVED');
                } elseif ($operation->getType() === RagOperationType::UPSERT_FILE) {
                    $document->markReady();
                } elseif ($operation->getType() === RagOperationType::DELETE_FILE) {
                    $document->markDeleted();
                }
            }
            return;
        }
        if ($document !== null && !$operation->controlsDocument()) {
            $operation->fail('PINECONE_OPERATION_SUPERSEDED');
            return;
        }
        $now ??= new DateTimeImmutable();
        $assistant = $this->reference($operation);
        try {
            if ($operation->getProviderOperationId() === null && $operation->getType() === RagOperationType::DELETE_FILE && $document !== null) {
                // A persisted delete intent can be replayed idempotently after
                // the global cutoff is lifted. No source content is resent.
                $remote = $this->provider->deleteFile($operation->getWorkspace()->getId(), $assistant, $document->getProviderFileId());
            } else {
                $remote = $operation->getProviderOperationId() === null
                    ? $this->findAmbiguousOperation($operation, $assistant)
                    : $this->provider->describeOperation(
                        $operation->getWorkspace()->getId(),
                        $assistant,
                        $operation->getProviderOperationId(),
                    );
            }
            if ($remote === null) {
                if ($operation->getAttemptCount() >= 10) {
                    $operation->fail('PINECONE_RECONCILE_UNRESOLVED');
                    if ($operation->controlsDocument()) {
                        $document?->fail('PINECONE_RECONCILE_UNRESOLVED');
                    }
                } else {
                    $operation->scheduleRetry(
                        $now->modify('+' . self::RETRY_SECONDS . ' seconds'),
                        'PINECONE_RECONCILE_PENDING',
                    );
                }

                return;
            }
            if ($document !== null && (
                $remote->providerFileId !== $document->getProviderFileId()
                || !$this->sameType($operation->getType(), $remote->type)
                || ($operation->getProviderOperationId() !== null
                    && $operation->getProviderOperationId() !== $remote->operationId)
            )) {
                throw new PineconeClientException('PINECONE_OPERATION_MISMATCH');
            }
            if ($document !== null && $this->em->contains($document)) {
                $this->em->refresh($document);
            }
            if ($document !== null && !$operation->controlsDocument()) {
                $operation->fail('PINECONE_OPERATION_SUPERSEDED');
                return;
            }
            if ($operation->getProviderOperationId() === null) {
                $operation->markProcessing($remote->operationId);
            }
            $this->apply($operation, $remote, $now);
        } catch (PineconeClientException $error) {
            if ($document !== null && $this->em->contains($document)) {
                $this->em->refresh($document);
            }
            if ($document !== null && !$operation->controlsDocument()) {
                $operation->fail('PINECONE_OPERATION_SUPERSEDED');
                return;
            }
            if ($operation->getType() === RagOperationType::DELETE_FILE && $error->safeCode === 'PINECONE_NOT_FOUND') {
                $operation->complete();
                return;
            }
            $attempts = $operation->getAttemptCount();
            // An upload that keeps failing used to be retried every 30 s for
            // ever (364 attempts seen). It now fails after 20 tries and the
            // import's hourly retry takes over. A delete is never abandoned:
            // the file would stay at the provider.
            if ($operation->getType() !== RagOperationType::DELETE_FILE && $attempts >= 20) {
                $operation->fail($error->safeCode);
                if ($operation->controlsDocument()) {
                    $document->fail($error->safeCode);
                }
                return;
            }
            $operation->scheduleRetry(
                $now->modify('+' . min(3600, self::RETRY_SECONDS * 2 ** min(7, $attempts)) . ' seconds'),
                $error->safeCode,
            );
        }
    }

    private function findAmbiguousOperation(
        RagRemoteOperationEntity $operation,
        RagAssistantReference $assistant,
    ): ?RagProviderOperation {
        $document = $operation->getDocument();
        if ($document === null) {
            return null;
        }
        $candidates = $this->provider->listOperations(
            $operation->getWorkspace()->getId(),
            $assistant,
            maxPages: 3,
            maxItems: 100,
        );
        $matching = [];
        foreach ($candidates as $candidate) {
            if (
                $candidate->providerFileId === $document->getProviderFileId()
                && $this->sameType($operation->getType(), $candidate->type)
                && $candidate->createdAt !== null
                && $candidate->createdAt->getTimestamp() >= $operation->getCreatedAt()->getTimestamp()
            ) {
                $matching[] = $candidate;
            }
        }

        // File ids survive replacements. An older upload (or several matching
        // uploads) cannot prove which mutation timed out.
        return count($matching) === 1 ? $matching[0] : null;
    }

    private function apply(
        RagRemoteOperationEntity $operation,
        RagProviderOperation $remote,
        DateTimeImmutable $now,
    ): void {
        $status = strtolower($remote->status);
        $document = $operation->getDocument();
        if (in_array($status, ['completed', 'succeeded', 'success'], true)) {
            $units = $remote->ingestionUnits === null ? null : (int) ceil($remote->ingestionUnits);
            $operation->complete($units);
            if ($document !== null && $operation->getType() === RagOperationType::UPSERT_FILE) {
                // A completed upload proves that the Assistant accepts traffic.
                $operation->getAssistant()->markReady();
            }
            if ($units !== null) {
                $metric = new RagUsageMetricEntity(
                    $operation->getAssistant(),
                    RagUsageKind::INGESTION,
                    $units,
                    'ingestion_unit',
                    operation: $operation,
                );
                $this->usage->add($metric);
            }

            return;
        }
        if (in_array($status, ['failed', 'failure', 'cancelled', 'canceled'], true)) {
            $safeCode = $remote->safeErrorCode ?? 'PINECONE_OPERATION_FAILED';
            $operation->fail($safeCode);
            $document?->fail($safeCode);

            return;
        }
        $operation->scheduleRetry($now->modify('+' . self::RETRY_SECONDS . ' seconds'), 'PINECONE_OPERATION_PENDING');
    }

    private function sameType(RagOperationType $expected, string $actual): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $actual));

        return match ($expected) {
            RagOperationType::UPSERT_FILE => in_array($normalized, ['upsert_file', 'upload_file'], true),
            RagOperationType::DELETE_FILE => $normalized === 'delete_file',
            RagOperationType::RECONCILE => false,
        };
    }

    private function reference(RagRemoteOperationEntity $operation): RagAssistantReference
    {
        $assistant = $operation->getAssistant();

        return new RagAssistantReference(
            'pinecone',
            $assistant->getAssistantName(),
            $assistant->getDataHost(),
            $assistant->getRegion(),
            $assistant->getStatus()->value,
        );
    }
}
