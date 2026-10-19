<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;

final class TranscriptionActionDocumentLookup
{
    public function __construct(
        private LibraryItemRepositoryInterface $documents,
        private EntityManagerInterface $entityManager,
        private EditorDocumentFormatter $formatter,
        private TranscriptionActionDocumentIdentity $identity,
    ) {
    }

    public function find(
        TranscriptionEntity $transcription,
        TranscriptionWorkspaceAction $action,
        UserEntity $user,
    ): ?DocumentEntity {
        try {
            $document = $this->documents->ofExternalId(
                $this->identity->forAction($transcription, $action, $user)
            );
        } catch (LibraryItemNotFoundException) {
            return null;
        }

        if (!$document instanceof DocumentEntity) {
            return null;
        }

        if ($this->repairGeneratedEditorValue($document)) {
            $this->entityManager->flush();
        }

        return $document;
    }

    private function repairGeneratedEditorValue(DocumentEntity $document): bool
    {
        if ($document->getEditorVersion() > 1) {
            return false;
        }

        $content = (string) ($document->getContent()->value ?? '');
        if (!$this->containsMarkdownTable($content)) {
            return false;
        }

        $editorValue = $this->formatter->normalizeEditorValue($document->getEditorValue());
        foreach ($editorValue['blocks'] ?? [] as $block) {
            if (($block['type'] ?? null) === 'table') {
                return false;
            }
        }

        $document->setEditorValue($this->formatter->markdownToEditorValue($content));
        return true;
    }

    private function containsMarkdownTable(string $markdown): bool
    {
        return preg_match('/^\s*\|.+\|\s*$/m', $markdown) === 1
            && preg_match('/^\s*\|[\s:|-]+\|\s*$/m', $markdown) === 1;
    }
}
