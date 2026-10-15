<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Temporal;

use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Microsoft\Infrastructure\Commands\ProcessSharePointImportCommand;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\ValueObjects\RagDocumentStatus;
use Shared\Domain\ValueObjects\Id;
use Temporal\Activity;

final class SharePointImportActivity implements SharePointImportActivityInterface
{
    public function __construct(
        private ProcessSharePointImportCommand $process,
        private SharePointImportJobRepositoryInterface $jobs,
        private RagRemoteDocumentRepositoryInterface $documents,
        private EntityManagerInterface $em,
    ) {}

    public function process(SharePointImportWorkflowInput $input): SharePointImportWorkflowResult
    {
        // Hash only: activity heartbeats must not expose business identifiers.
        Activity::heartbeat(['import' => substr(hash('sha256', $input->importId), 0, 16)]);
        $id = new Id($input->importId);
        $job = $this->jobs->findById($id);
        if ($job !== null) {
            // Temporal workers keep their EntityManager between activity calls.
            // Read cancellation/retry changes committed by other processes.
            $this->em->refresh($job);
        }
        if ($job !== null && ($job->getState() === SharePointImportState::QUEUED || $job->isReadyForRetry())) {
            try {
                ($this->process)($input->importId);
            } catch (\Throwable) {
                // The import service writes a safe retry/failure state itself.
            }
        }

        $job = $this->jobs->findById($id);
        if ($job === null) {
            return new SharePointImportWorkflowResult('cancelled');
        }
        $this->em->refresh($job);
        if ($job->getState() === SharePointImportState::SUCCEEDED) {
            $provenance = $job->getProvenance();
            $remote = $provenance === null ? null : $this->documents->findForProvenance(
                $job->getWorkspace()->getId(), $provenance->getId(),
            );
            if ($remote !== null) {
                $this->em->refresh($remote);
            }
            return match ($remote?->getStatus()) {
                RagDocumentStatus::READY => new SharePointImportWorkflowResult('succeeded'),
                RagDocumentStatus::FAILED, null => new SharePointImportWorkflowResult('failed'),
                RagDocumentStatus::STALE, RagDocumentStatus::DELETING, RagDocumentStatus::DELETED
                    => new SharePointImportWorkflowResult('cancelled'),
                default => new SharePointImportWorkflowResult('indexing', (new \DateTimeImmutable('+30 seconds'))->format(DATE_ATOM)),
            };
        }
        return new SharePointImportWorkflowResult(
            $job->getState()->value,
            $job->getNextAttemptAt()?->format(DATE_ATOM),
        );
    }
}
