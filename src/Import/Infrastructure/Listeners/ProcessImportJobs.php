<?php

declare(strict_types=1);

namespace Import\Infrastructure\Listeners;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Meta;
use Cron\Domain\Events\CronEvent;
use Doctrine\ORM\EntityManagerInterface;
use Import\Domain\Entities\ImportJobEntity;
use Import\Domain\ValueObjects\Meta as ImportJobMeta;
use Import\Domain\Repositories\ImportJobRepositoryInterface;
use Import\Domain\Services\MigrationAdapterInterface;
use Import\Domain\ValueObjects\ImportJobStatus;
use Import\Domain\ValueObjects\ImportSource;
use Import\Domain\ValueObjects\SortParameter;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Throwable;

/**
 * Cron listener that processes pending import jobs.
 *
 * This listener picks up pending import jobs, parses the uploaded files
 * using the appropriate migration adapter, and creates conversation entities.
 */
class ProcessImportJobs
{
    private const BATCH_SIZE = 100; // Number of conversations per batch
    private const MAX_JOBS_PER_RUN = 10; // Max jobs to process per cron run

    /** External ids persisted in this batch but not flushed yet: the database cannot see them. */
    private array $persistedThisRun = [];

    public function __construct(
        private ImportJobRepositoryInterface $jobRepo,
        private LibraryItemRepositoryInterface $libraryRepo,
        private ServiceCollectionInterface $serviceCollection,
        private EntityManagerInterface $em
    ) {}

    public function __invoke(CronEvent $event): void
    {
        $handled = [];
        $processedJobsThisRun = 0;

        // Continue imports that users already see as running before starting new ones.
        $processingJobs = $this->jobRepo
            ->filterByStatus(ImportJobStatus::PROCESSING)
            ->sort(SortDirection::ASC, SortParameter::STARTED_AT)
            ->setMaxResults(new MaxResults(self::MAX_JOBS_PER_RUN));

        foreach ($processingJobs as $job) {
            $this->processJob($job);
            $handled[$job->getId()->getValue()->toString()] = true;
            $processedJobsThisRun++;
        }

        $remaining = self::MAX_JOBS_PER_RUN - $processedJobsThisRun;
        if ($remaining <= 0) {
            return;
        }

        // Start the oldest queued jobs only after existing imports get a chance to advance.
        $pendingJobs = $this->jobRepo
            ->filterByStatus(ImportJobStatus::PENDING)
            ->sort(SortDirection::ASC, SortParameter::CREATED_AT)
            ->setMaxResults(new MaxResults($remaining));

        foreach ($pendingJobs as $job) {
            if (isset($handled[$job->getId()->getValue()->toString()])) {
                continue;
            }

            $this->processJob($job);
        }
    }

    private function processJob(ImportJobEntity $job): void
    {
        // Mark as processing
        if ($job->getStatus() === ImportJobStatus::PENDING) {
            $job->setStatus(ImportJobStatus::PROCESSING);
            $this->em->flush();
        }

        // Find the appropriate adapter
        $adapter = $this->findAdapter($job->getSource());
        if ($adapter === null) {
            $job->setStatus(ImportJobStatus::FAILED);
            $job->setErrorMessage('No migration adapter found for source: ' . $job->getSource()->value);
            $this->em->flush();
            return;
        }

        try {
            // Process conversations
            $adapter->prepare($job);
            $offset = $job->getProcessedCount();
            $processedThisRun = 0;
            $this->persistedThisRun = [];

            foreach ($adapter->parse($job, $offset, self::BATCH_SIZE) as $conversation) {
                if ($conversation instanceof ConversationEntity) {
                    $this->importConversation($job, $conversation);
                } elseif (is_string($conversation)) {
                    $this->recordSkippedConversation($job, $conversation);
                } else {
                    $this->recordSkippedConversation($job, 'empty_or_unimportable');
                }

                $processedThisRun++;

                // Limit batch size
                if ($processedThisRun >= self::BATCH_SIZE) {
                    $this->em->flush();
                    return; // Continue in next cron run
                }
            }

            // All done
            $job->setStatus(ImportJobStatus::COMPLETED);
        } catch (Throwable $e) {
            $job->setStatus(ImportJobStatus::FAILED);
            $job->setErrorMessage($e->getMessage());
        }

        try {
            $adapter->cleanup($job);
        } catch (Throwable $e) {
            // Ignore cleanup errors
        }

        $this->em->flush();
    }

    private function recordSkippedConversation(
        ImportJobEntity $job,
        string $reason
    ): void {
        $job->incrementSkippedCount();
        $job->incrementProcessedCount();

        $data = $job->getMeta()->data ?? [];
        $skipReasons = $data['skip_reasons'] ?? [];
        $skipReasons[$reason] = ($skipReasons[$reason] ?? 0) + 1;
        $data['skip_reasons'] = $skipReasons;

        $job->setMeta(new ImportJobMeta($data));
    }

    private function findAdapter(ImportSource $source): ?MigrationAdapterInterface
    {
        try {
            $adapters = $this->serviceCollection->ofType(MigrationAdapterInterface::class);
            foreach ($adapters as $key => $adapter) {
                if ($key === $source->value) {
                    return $adapter;
                }
            }
        } catch (Throwable) {
            // Ignore adapter collection errors
        }

        return null;
    }

    private function importConversation(
        ImportJobEntity $job,
        ConversationEntity $conversation
    ): void {
        // Extract original ID from metadata (set by adapter)
        $meta = $conversation->getMeta()->data ?? [];
        $originalId = $meta['_original_id'] ?? null;

        if ($originalId === null) {
            // If no original ID, skip this conversation
            $this->recordSkippedConversation($job, 'missing_original_id');
            return;
        }

        $externalId = $job->getSource()->value . ':' . $originalId;

        // Check for duplicate by external ID: in this batch, then in the
        // database. Only "not found" means new; any other error stops the job
        // instead of importing a second copy.
        if (isset($this->persistedThisRun[$externalId])) {
            $this->recordSkippedConversation($job, 'duplicate');
            return;
        }
        try {
            $this->libraryRepo
                ->filterByWorkspace($job->getWorkspace())
                ->ofExternalId(new ExternalId($externalId));
            // If we get here, it already exists
            $this->recordSkippedConversation($job, 'duplicate');
            return;
        } catch (LibraryItemNotFoundException) {
            // No existing conversation found, proceed with import
        }

        // Set external ID for duplicate detection
        $conversation->setExternalId(new ExternalId($externalId));

        // Update metadata with import information
        $meta['migration'] = [
            'provider' => $job->getSource()->value,
            'imported_at' => time(),
            'original_id' => $originalId,
        ];
        // Remove temporary _original_id
        unset($meta['_original_id']);
        $conversation->setMeta(new Meta($meta));

        // Persist the conversation (messages are already added via cascade)
        $this->em->persist($conversation);
        $this->persistedThisRun[$externalId] = true;

        $job->incrementProcessedCount();
    }
}
