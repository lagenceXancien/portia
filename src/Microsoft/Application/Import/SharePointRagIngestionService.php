<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Rag\Application\Services\ManagedRagIngestionService;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Throwable;

final class SharePointRagIngestionService
{
    public function __construct(
        private SharePointMalwareScannerInterface $scanner,
        private SharePointImportPolicy $policy,
        private DocumentReader $reader,
        private SharePointDocumentProvenanceRepositoryInterface $provenance,
        private ManagedRagIngestionService $managedRag,
        private EntityManagerInterface $em,
        private ?SafeFileRemover $files = null,
    ) {}

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function ingest(
        SharePointImportJobEntity $job,
        SharePointContentDownload $download,
        string $applicationId,
        ?callable $beforeIndexing = null,
        ?int $attempt = null,
    ): SharePointDocumentProvenanceEntity {
        $attempt ??= $job->getAttemptCount();
        $guard = new SharePointImportAttemptGuard($this->em);
        $record = null;
        try {
            $guard->transition($job, $attempt, SharePointImportState::DOWNLOADING, fn() => $job->recordDownload($download->bytes));
            $this->scanner->assertClean($download->privatePath);
            $this->policy->assertObservedMime($job->getSourceName(), $job->getSourceMime(), $download->mimeType);
            $guard->transition($job, $attempt, SharePointImportState::SCANNING, fn() => $job->beginExtraction());
            $extension = strtolower(pathinfo($job->getSourceName(), PATHINFO_EXTENSION));
            $contents = file_get_contents($download->privatePath);
            if (!is_string($contents)) { throw new DomainException('Imported file cannot be read from quarantine.'); }
            $text = $this->reader->read($contents, $extension);
            if (!is_string($text) || trim($text) === '') { throw new SharePointImportContentException('IMPORT_NO_EXTRACTABLE_TEXT'); }
            $guard->transition($job, $attempt, SharePointImportState::EXTRACTING, static fn() => null);
            // Remote version revalidation stays outside the publication lock.
            if ($beforeIndexing !== null) { $beforeIndexing(); }
            [$record, $previous] = $guard->transition($job, $attempt, SharePointImportState::EXTRACTING,
                function () use ($job, $attempt, $download, $applicationId): array {
                    $job->beginIndexing();
                    $previous = $this->provenance->latestForWorkspaceItem($job->getWorkspace()->getId(), $job->getBinding()->getDrive(), $job->getItemId());
                    $record = new SharePointDocumentProvenanceEntity(
                        $job->getBinding(), null, $job->getActor(), $job->getItemId(), $job->getSourceWebUrl(),
                        $job->getExpectedEtag(), $job->getSourceCtag(), $download->sha256, $download->bytes,
                        $download->mimeType, $job->getSourceModifiedAt(), $applicationId,
                        ($previous?->getSourceVersion() ?? 0) + 1, $previous, sourceName: $job->getSourceName(),
                    );
                    $this->provenance->add($record);
                    $job->attachAttemptProvenance($record, $attempt);
                    return [$record, $previous];
                });
            $remote = $this->managedRag->ingest($record, $download->privatePath, $job->getSourceName(), $text);
            if ($remote === null) { throw new SharePointImportRetryableException('KNOWLEDGE_SERVICE_UNAVAILABLE'); }
            $published = $guard->transition($job, $attempt, SharePointImportState::INDEXING, function () use ($job, $record, $previous): bool {
                if ($job->getProvenance()?->getId()->equals($record->getId()) !== true) {
                    return false;
                }
                if ($previous !== null && $previous->getBinding()->getId()->equals($job->getBinding()->getId())) { $previous->markSourceChanged(); }
                $job->succeed(null, $record);
                return true;
            });
            if (!$published) { throw new DomainException('SharePoint publication belongs to another import attempt.'); }
            return $record;
        } catch (Throwable $error) {
            $this->em->wrapInTransaction(function () use ($job, $attempt, $record, $error): void {
                // Never flush a stale worker's state over cancellation or a later attempt.
                $this->em->refresh($job, LockMode::PESSIMISTIC_WRITE);
                $alreadyPublished = $job->getAttemptCount() === $attempt
                    && $job->getState() === SharePointImportState::SUCCEEDED
                    && $record !== null && $job->getProvenance()?->getId()->equals($record->getId()) === true;
                if ($record !== null && !$alreadyPublished) { $this->managedRag->invalidateProvenance($record); }
                if ($job->isCurrentAttempt($attempt) && $error instanceof DomainException) { $job->fail($error instanceof SharePointImportContentException ? $error->publicCode : 'IMPORT_POLICY_FAILED'); }
                $this->em->flush();
            });
            throw $error;
        } finally {
            if (is_file($download->privatePath)) { $this->files()->removeFile($download->privatePath, FileRemovalPurpose::TEMPORARY); }
        }
    }
}