<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use DomainException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Rag\Application\Services\ManagedRagIngestionService;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Throwable;
use User\Domain\Entities\UserEntity;

final class SharePointImportService
{
    public function __construct(
        private SharePointBrowserInterface $browser,
        private SharePointImportPolicy $policy,
        private SharePointImportJobRepositoryInterface $jobs,
        private SharePointDocumentProvenanceRepositoryInterface $provenance,
        private SharePointImportQuota $quota,
        private SharePointContentReaderInterface $content,
        private SharePointRagIngestionService $ingestion,
        private ManagedRagIngestionService $managedRag,
        private RagRemoteDocumentRepositoryInterface $remoteDocuments,
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function request(
        UserEntity $actor,
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
        string $itemId,
        ?string $expectedEtag,
        string $idempotencyKey,
    ): SharePointImportJobEntity {
        if (!$binding->getWorkspace()->getId()->equals($context->workspaceId)) {
            throw new DomainException('SharePoint import target is unavailable.');
        }
        $this->assertBindingAvailable($binding, $context);
        $existing = $this->jobs->findForWorkspaceAndIdempotency($context->workspaceId, $idempotencyKey);
        if ($existing !== null) {
            if (
                !$existing->getBinding()->getId()->equals($binding->getId())
                || !hash_equals($existing->getItemId(), $itemId)
                || ($expectedEtag !== null && $existing->getExpectedEtag() !== $expectedEtag)
            ) {
                throw new DomainException('Idempotency key is already bound to another import.');
            }
            if ($this->deservesRetry($existing, $context, $binding, $itemId)) {
                $this->quota->assertCanQueue($binding);
                $existing->requeue();
                $this->em->flush();
            }
            return $existing;
        }
        $this->quota->assertCanQueue($binding);
        $item = $this->browser->itemWithinRoot(
            $context,
            $binding->getDrive(),
            $itemId,
            $binding->getFolderItemId(),
        );
        $mime = $this->policy->assertAllowed($item);
        if ($expectedEtag !== null && !hash_equals($expectedEtag, (string) $item->etag)) {
            throw new DomainException('SharePoint source changed before import reservation.');
        }
        $equivalent = $this->provenance->findEquivalent(
            $context->workspaceId,
            $binding->getDrive(),
            $itemId,
            $item->etag,
        );
        if ($equivalent !== null
            && $equivalent->getBinding()->getId()->equals($binding->getId())
            && $equivalent->getState()->value !== 'deleted_local'
        ) {
            throw new DomainException('This SharePoint source version is already imported.');
        }
        $job = new SharePointImportJobEntity(
            $binding,
            $actor,
            $itemId,
            $item->etag,
            $item->displayName,
            $mime,
            $item->size,
            $item->webUrl,
            $item->ctag,
            $item->modifiedAt,
            $idempotencyKey,
        );
        $this->jobs->add($job);
        $this->em->flush();
        $this->record('microsoft.sharepoint.import_requested', $actor, $job);

        return $job;
    }

    public function process(
        SharePointImportJobEntity $job,
        GraphSecurityContext $context,
    ): SharePointDocumentProvenanceEntity {
        if (!$job->getWorkspace()->getId()->equals($context->workspaceId)) {
            throw new DomainException('SharePoint import is unavailable.');
        }
        // Serialize the short claim across all versions of this drive item.
        // Other files remain parallel; no lock is held during Graph/Pinecone I/O.
        $attempt = $this->em->wrapInTransaction(function () use ($job): ?int {
            $drive = $job->getBinding()->getDrive();
            $this->em->refresh($drive, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($job, LockMode::PESSIMISTIC_WRITE);
            if ($job->getState() !== SharePointImportState::QUEUED && !$job->isReadyForRetry()) {
                return null;
            }
            if ($this->jobs->hasProcessingForDriveItem(
                $job->getWorkspace()->getId(), $drive->getId(), $job->getItemId(), $job->getId(),
            )) {
                return null;
            }
            $job->beginDownload();
            $this->em->flush();
            return $job->getAttemptCount();
        });
        if ($attempt === null) {
            throw new DomainException('SharePoint import is already being processed or is not due.');
        }
        $download = null;
        try {
            $this->assertBindingAvailable($job->getBinding(), $context);
            $download = $this->content->download(
                $context,
                $job->getBinding(),
                $job->getItemId(),
                $job->getExpectedEtag(),
                $this->policy->maxBytes(),
            );
            // The same state may belong to a newer attempt; compare its generation too.
            (new SharePointImportAttemptGuard($this->em))->transition(
                $job, $attempt, SharePointImportState::DOWNLOADING, static fn() => null,
            );
            $this->assertBindingAvailable($job->getBinding(), $context);
            $observed = $this->browser->itemWithinRoot(
                $context,
                $job->getBinding()->getDrive(),
                $job->getItemId(),
                $job->getBinding()->getFolderItemId(),
            );
            if ($job->getExpectedEtag() !== null && !hash_equals($job->getExpectedEtag(), (string) $observed->etag)) {
                throw new DomainException('SharePoint source changed during download.');
            }
            $record = $this->ingestion->ingest($job, $download, $context->clientId->value,
                function () use ($job, $context): void {
                    // Extraction can be slow. The version checked after download
                    // is not proof that it is still current at publication time.
                    $current = $this->browser->itemWithinRoot($context, $job->getBinding()->getDrive(),
                        $job->getItemId(), $job->getBinding()->getFolderItemId());
                    if ($job->getExpectedEtag() === null
                        || !hash_equals($job->getExpectedEtag(), (string) $current->etag)
                    ) {
                        throw new GraphClientException('SHAREPOINT_SOURCE_CHANGED', 'SharePoint source changed before indexing.');
                    }
                },
                attempt: $attempt,
            );
            $actor = $job->getActor();
            if ($actor !== null) {
                $this->record('microsoft.sharepoint.import_succeeded', $actor, $job);
            }
            return $record;
        } catch (Throwable $error) {
            if ($download !== null && is_file($download->privatePath)) {
                $this->files()->removeFile($download->privatePath, FileRemovalPurpose::TEMPORARY);
            }
            $owned = $this->em->wrapInTransaction(function () use ($job, $attempt, $error): bool {
                $this->em->refresh($job, LockMode::PESSIMISTIC_WRITE);
                if (!$job->isCurrentAttempt($attempt)) { return false; }
                if ($this->isRetryable($error)) {
                    $job->retryLater($this->retryCode($error), new \DateTimeImmutable(),
                        $error instanceof SharePointImportRetryableException ? $error->retryAfterSeconds : null);
                } else {
                    $job->fail($this->failureCode($error));
                }
                $this->em->flush();
                return true;
            });
            if ($owned && ($actor = $job->getActor()) !== null) {
                $this->record('microsoft.sharepoint.import_failed', $actor, $job);
            }
            throw $error;
        }
    }

    public function cancel(UserEntity $actor, SharePointImportJobEntity $job): void
    {
        $cancelled = $this->em->wrapInTransaction(function () use ($job): bool {
            $this->em->refresh($job, LockMode::PESSIMISTIC_WRITE);
            if (in_array($job->getState(), [SharePointImportState::SUCCEEDED, SharePointImportState::FAILED], true)) { return false; }
            $record = $job->getProvenance();
            $job->cancel();
            if ($record !== null) { $this->managedRag->invalidateProvenance($record); }
            $this->em->flush();
            return true;
        });
        if (!$cancelled) { throw new DomainException('A terminal SharePoint import cannot be cancelled.'); }
        $this->record('microsoft.sharepoint.import_cancelled', $actor, $job);
    }

    /** Revalidate a scheduler's stale selection under the same lock as worker claims. */
    public function recoverInterrupted(SharePointImportJobEntity $job, \DateTimeImmutable $now, \DateTimeImmutable $cutoff): bool
    {
        return $this->em->wrapInTransaction(function () use ($job, $now, $cutoff): bool {
            $this->em->refresh($job, LockMode::PESSIMISTIC_WRITE);
            if (!$job->isCurrentAttempt($job->getAttemptCount()) || $job->getUpdatedAt() >= $cutoff) { return false; }
            $record = $job->getProvenance();
            $job->recoverInterrupted($now);
            if ($record !== null) { $this->managedRag->invalidateProvenance($record); }
            $this->em->flush();
            return true;
        });
    }
    public function freshness(
        SharePointDocumentProvenanceEntity $record,
        GraphSecurityContext $context,
    ): SharePointDocumentProvenanceEntity {
        try {
            $item = $this->browser->itemWithinRoot(
                $context,
                $record->getDrive(),
                $record->getItemId(),
                $record->getBinding()->getFolderItemId(),
            );
        } catch (GraphClientException $error) {
            // A transient failure or a user's denied access is not evidence that
            // the workspace's shared source was deleted. Let callers retry it.
            if ($context->mode !== GraphAccessMode::SERVICE
                || (!in_array($error->httpStatus, [404, 410], true)
                    && $error->publicCode !== 'SHAREPOINT_ITEM_UNAVAILABLE')
            ) {
                throw $error;
            }
            $record->markSourceMissing();
            try {
                $this->managedRag->remove($record);
            } catch (Throwable) {
            }
            $this->em->flush();

            return $record;
        }
        if ($item->etag !== $record->getEtag()) {
            $record->markSourceChanged();
            try {
                $this->managedRag->markStale($record);
            } catch (Throwable) {
            }
        }
        $this->em->flush();
        return $record;
    }

    private function record(string $event, UserEntity $actor, SharePointImportJobEntity $job): void
    {
        $this->audit?->recordBestEffort(
            $event,
            'success',
            'user',
            (string) $actor->getId(),
            'sharepoint_import',
            substr(hash('sha256', (string) $job->getId()), 0, 16),
            (string) $job->getWorkspace()->getId(),
            ['state' => $job->getState()->value],
        );
    }

    private function assertBindingAvailable(SharePointBindingEntity $binding, GraphSecurityContext $context): void
    {
        $connection = $binding->getSite()->getConnection();
        if (!$binding->getWorkspace()->getId()->equals($context->workspaceId)
            || !$connection->getId()->equals($context->connectionId)
            || !$connection->getTenantId()->equals($context->tenantId)
            || !$connection->isActive()
            || !$binding->getSite()->isActive()
            || $binding->getDrive()->getState() !== SharePointResourceState::ACTIVE
            || $binding->getState() !== SharePointResourceState::ACTIVE
        ) {
            throw new GraphClientException('SHAREPOINT_SOURCE_ACCESS_REQUIRED', 'SharePoint import target is unavailable.');
        }
    }

    private function isRetryable(Throwable $error): bool
    {
        return $error instanceof SharePointImportRetryableException
            || $error instanceof GraphClientException
            && in_array($error->publicCode, [
                'GRAPH_TIMEOUT',
                'GRAPH_THROTTLED',
                'GRAPH_UNAVAILABLE',
                'GRAPH_CIRCUIT_OPEN',
                'TOKEN_ENDPOINT_UNAVAILABLE',
            ], true);
    }

    private function retryCode(Throwable $error): string
    {
        return $error instanceof GraphClientException || $error instanceof SharePointImportRetryableException
            ? $error->publicCode : 'IMPORT_RETRY';
    }

    private function failureCode(Throwable $error): string
    {
        if ($error instanceof GraphClientException) {
            return $error->publicCode;
        }
        if ($error instanceof SharePointImportContentException) {
            return $error->publicCode;
        }
        if ($error instanceof \Ai\Infrastructure\Exceptions\UnreadableDocumentException) {
            return 'IMPORT_UNREADABLE';
        }

        return 'IMPORT_FAILED';
    }

    /** The file itself was refused: the same version will fail the same way. */
    private const CONTENT_FAILURES = [
        'IMPORT_POLICY_FAILED',
        'IMPORT_MALWARE_DETECTED',
        'IMPORT_UNREADABLE',
        'IMPORT_NO_EXTRACTABLE_TEXT',
        'IMPORT_MIME_MISMATCH',
        'GRAPH_NOT_FOUND',
        'SHAREPOINT_ITEM_UNAVAILABLE',
        'SHAREPOINT_SOURCE_CHANGED',
    ];

    /**
     * Called for every file at each full sync pass (every few minutes). Until
     * 02/10 only IMPORT_FAILED was ever retried: a scanner outage, an expired
     * Microsoft token, a Pinecone quota or an old race left documents out of
     * AX BRAIN for good unless the file was edited in SharePoint.
     */
    private function deservesRetry(
        SharePointImportJobEntity $job,
        GraphSecurityContext $context,
        SharePointBindingEntity $binding,
        string $itemId,
    ): bool {
        // ponytail: one hour between automatic retries of the same version, so
        // a lasting cause costs four attempts an hour, never a loop.
        $settled = $job->getUpdatedAt() < new \DateTimeImmutable('-1 hour');
        if ($job->getState() === SharePointImportState::FAILED) {
            return ($job->getErrorCode() === 'IMPORT_FAILED' && $job->getAttemptCount() < SharePointImportJobEntity::MAX_ATTEMPTS)
                || ($settled && !in_array($job->getErrorCode(), self::CONTENT_FAILURES, true));
        }
        if ($job->getState() !== SharePointImportState::SUCCEEDED || !$settled) {
            return false;
        }
        $remote = $this->remoteDocuments->findForWorkspaceItem($context->workspaceId, $binding->getId(), $itemId);

        // Imported but not (or no longer) searchable: no remote copy, a failed
        // or stale one, or a ready one still tied to an older version.
        return $remote === null
            || in_array($remote->getStatus(), [RagDocumentStatus::FAILED, RagDocumentStatus::STALE, RagDocumentStatus::DELETED], true)
            || ($remote->getStatus() === RagDocumentStatus::READY
                && $remote->getProvenance()->getState() !== \Microsoft\Domain\ValueObjects\SharePointProvenanceState::CURRENT);
    }

    /**
     * The files of a source that are not searchable, by name, with what went
     * wrong and the import to retry when retrying can change anything.
     *
     * @return list<array{item_id:string,name:string,url:string,reason:string,retry_id:?string}>
     */
    public function problemFiles(SharePointBindingEntity $binding): array
    {
        $workspaceId = $binding->getWorkspace()->getId();
        $latest = [];
        foreach ($this->jobs->listForBinding($workspaceId, $binding->getId()) as $job) {
            $current = $latest[$job->getItemId()] ?? null;
            if ($current === null || $job->getUpdatedAt() > $current->getUpdatedAt()) {
                $latest[$job->getItemId()] = $job;
            }
        }
        $remote = [];
        foreach ($this->remoteDocuments->listForBinding($workspaceId, $binding->getId()) as $document) {
            $remote[$document->getItemId()] = $document;
        }

        $files = [];
        foreach ($latest as $itemId => $job) {
            $reason = match (true) {
                $job->getState() === SharePointImportState::FAILED => $job->getErrorCode() ?? 'IMPORT_FAILED',
                $job->getState() === SharePointImportState::SUCCEEDED
                    && ($remote[$itemId] ?? null)?->getStatus() === RagDocumentStatus::FAILED
                    => $remote[$itemId]->getErrorCode() ?? 'INDEXING_FAILED',
                default => null,
            };
            if ($reason === null) {
                continue;
            }
            $files[] = [
                'item_id' => (string) $itemId,
                'name' => $job->getSourceName(),
                'url' => $job->getSourceWebUrl(),
                'reason' => $reason,
                'retry_id' => in_array($reason, self::CONTENT_FAILURES, true) ? null : (string) $job->getId(),
            ];
        }

        return $files;
    }

    /** « Réessayer » on one file: only when its content is not the cause. */
    public function requeueFile(SharePointBindingEntity $binding, string $jobId): bool
    {
        foreach ($this->jobs->listForBinding($binding->getWorkspace()->getId(), $binding->getId()) as $job) {
            if ((string) $job->getId() !== $jobId) {
                continue;
            }
            if (!in_array($job->getState(), [SharePointImportState::FAILED, SharePointImportState::SUCCEEDED], true)
                || in_array($job->getErrorCode(), self::CONTENT_FAILURES, true)) {
                return false;
            }
            $job->requeue();
            $this->em->flush();

            return true;
        }

        return false;
    }

    /**
     * « Réessayer » on a source: retry every file that failed for a cause
     * other than its content, without waiting for the hourly retry.
     */
    public function requeueFailedForBinding(SharePointBindingEntity $binding): int
    {
        $count = 0;
        foreach ($this->jobs->listForBinding($binding->getWorkspace()->getId(), $binding->getId()) as $job) {
            if ($job->getState() === SharePointImportState::FAILED
                && !in_array($job->getErrorCode(), self::CONTENT_FAILURES, true)) {
                $job->requeue();
                $count++;
            }
        }
        $this->em->flush();

        return $count;
    }
}
