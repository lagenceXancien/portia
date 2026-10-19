<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The page of the Library a Canvas document is edited in (02/10): the document editor itself,
 * with its AI, its comment threads and its media, embedded in the chat's Canvas. One page per
 * Canvas document, shared by whoever edits it; it says which version of the document it holds,
 * and is brought back to the document when that changed elsewhere (the assistant, a restore).
 */
final class CanvasDocuments
{
    public function __construct(
        private LibraryItemRepositoryInterface $documents,
        private EntityManagerInterface $em,
        private CanvasEditorValue $canvas = new CanvasEditorValue(),
    ) {
    }

    /** The page for this document, made from it the first time, in step with its version. */
    public function page(ArtifactEntity $artifact, WorkspaceEntity $workspace, UserEntity $user): DocumentEntity
    {
        $page = $this->find($artifact);
        if ($page === null) {
            $page = new DocumentEntity($workspace, $user, $artifact->getModel(), new Title((string) ($artifact->getTitle()->value ?? 'Canvas')));
            $page->setExternalId(self::externalId($artifact));
            $page->addMeta('canvas_artifact_id', (string) $artifact->getId());
            // In the conversation's folder: the page is shared as the conversation is.
            $folder = $artifact->getConversation()?->getWorkFolder();
            if ($folder !== null) { $page->setWorkFolder($folder); }
            $this->load($page, $artifact);
            $this->documents->add($page);
            $this->em->flush();

            return $page;
        }

        if ((int) $page->getMeta('canvas_artifact_version') !== $artifact->getVersion()) {
            $this->load($page, $artifact);
            $this->em->flush();
        }

        return $page;
    }

    /** What the page holds, as the document's Markdown. */
    public function markdown(DocumentEntity $page): string
    {
        return $this->canvas->toMarkdown($page->getEditorValue() ?? ['blocks' => []]);
    }

    /** The page now holds this version of the document: it is not brought back again. */
    public function saved(DocumentEntity $page, ArtifactEntity $artifact): void
    {
        $page->addMeta('canvas_artifact_version', $artifact->getVersion());
        $page->addMeta('canvas_saved_value', $page->getEditorValue());
        $this->em->flush();
    }

    /**
     * Changes given up: the page as it was last saved, blocks, media and comment anchors
     * included -- rebuilt from the Markdown only when it has no such copy.
     */
    public function discard(DocumentEntity $page, ArtifactEntity $artifact): void
    {
        $saved = $page->getMeta('canvas_saved_value');
        if (is_array($saved) && (int) $page->getMeta('canvas_artifact_version') === $artifact->getVersion()) {
            $page->setEditorValue($saved);
            $page->setContent(new Content($this->canvas->toMarkdown($saved)));
        } else {
            $this->load($page, $artifact);
        }
        $this->em->flush();
    }

    public function find(ArtifactEntity $artifact): ?DocumentEntity
    {
        try {
            $page = $this->documents->ofExternalId(self::externalId($artifact));
        } catch (LibraryItemNotFoundException) {
            return null;
        }

        return $page instanceof DocumentEntity ? $page : null;
    }

    private function load(DocumentEntity $page, ArtifactEntity $artifact): void
    {
        $markdown = (string) $artifact->getContent()->value;
        $page->setContent(new Content($markdown));
        $page->setEditorValue($this->canvas->fromMarkdown($markdown));
        $page->addMeta('canvas_artifact_version', $artifact->getVersion());
        $page->addMeta('canvas_saved_value', $page->getEditorValue());
    }

    private static function externalId(ArtifactEntity $artifact): ExternalId
    {
        return new ExternalId('editor:canvas:' . $artifact->getId());
    }
}
