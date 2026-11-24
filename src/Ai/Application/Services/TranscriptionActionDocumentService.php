<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class TranscriptionActionDocumentService
{
    public function __construct(
        private LibraryItemReadPolicy $libraryReadPolicy,
        private TranscriptionActionDocumentLookup $documents,
        private TranscriptionAiGenerator $generator,
        private TranscriptionActionPromptBuilder $prompts,
        private TranscriptionActionDocumentFactory $factory,
        private TranscriptionActionDocumentWriter $writer,
        private ?MeetingReportService $reports = null,
    ) {
    }

    /** A meeting's follow-up email starts from its report, when it has one (30/10). */
    private function prompt(TranscriptionEntity $transcription, TranscriptionWorkspaceAction $action): string
    {
        $report = $action === TranscriptionWorkspaceAction::FOLLOW_UP_EMAIL
            ? $this->reports?->find($transcription)
            : null;

        return $this->prompts->build(
            $transcription,
            $action,
            $report === null ? null : $this->reports?->markdown($report),
        );
    }

    /**
     * @return array{document:DocumentEntity,created:bool}
     */
    public function createOrFind(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): array {
        if (!$this->libraryReadPolicy->isGranted($user, $transcription, $workspace)) {
            throw new LibraryItemNotFoundException($transcription->getId());
        }

        $existing = $this->documents->find($transcription, $action, $user);
        if ($existing !== null) {
            return [
                'document' => $existing,
                'created' => false,
            ];
        }

        $generation = $this->generator->generate(
            $workspace,
            $this->prompt($transcription, $action),
            0.3,
            'The AI provider returned an empty transcription action document.',
        );
        $document = $this->factory->create(
            $transcription,
            $action,
            $workspace,
            $user,
            $generation,
        );
        $this->writer->save($document, $workspace, $generation);

        return [
            'document' => $document,
            'created' => true,
        ];
    }

    /**
     * The action's text for a page that takes it in, where the meeting was
     * recorded (e09): the same prompt, model and price as its document,
     * without a document of its own.
     */
    public function textFor(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): string {
        if (!$this->libraryReadPolicy->isGranted($user, $transcription, $workspace)) {
            throw new LibraryItemNotFoundException($transcription->getId());
        }

        $generation = $this->generator->generate(
            $workspace,
            $this->prompt($transcription, $action),
            0.3,
            'The AI provider returned an empty transcription action document.',
        );
        $this->writer->charge($workspace, $generation);

        return $generation->text;
    }
}
