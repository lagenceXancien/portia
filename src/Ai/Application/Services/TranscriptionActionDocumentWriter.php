<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionActionDocumentWriter
{
    public function __construct(
        private LibraryItemRepositoryInterface $documents,
        private EntityManagerInterface $entityManager,
        private WorkspaceCreditRecorder $credits,
    ) {
    }

    public function save(
        DocumentEntity $document,
        WorkspaceEntity $workspace,
        TranscriptionGenerationResult $generation,
    ): void {
        $this->documents->add($document);
        $this->credits->record($workspace, $generation->cost);
        $this->entityManager->flush();
    }

    /** The generation paid as a document's would be, for a page that takes its text (e09). */
    public function charge(WorkspaceEntity $workspace, TranscriptionGenerationResult $generation): void
    {
        $this->credits->record($workspace, $generation->cost);
        $this->entityManager->flush();
    }
}
