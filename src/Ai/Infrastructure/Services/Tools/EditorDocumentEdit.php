<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\EditorBlockAuthors;
use Ai\Application\Services\EditorBlockEdits;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Override;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Services\EditorAssetAccess;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Writes in the editor document open next to the conversation, block by
 * block. The page shows the change at once and the person can undo it; the
 * version before it stays in the document's history.
 */
class EditorDocumentEdit extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'editor_document_edit';

    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
        private LibraryItemAccessControl $access,
        private EditorDocumentRevisionService $revisions,
        private EntityManagerInterface $entityManager,
        private EditorDocumentFormatter $formatter = new EditorDocumentFormatter(),
        private EditorBlockEdits $edits = new EditorBlockEdits(),
        private EditorBlockAuthors $authors = new EditorBlockAuthors(),
        private ?EditorAssetAccess $assets = null,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Changes the editor document open next to this conversation, block by block. '
            . 'Address blocks by the ids that ' . EditorDocumentContext::LOOKUP_KEY . ' returns. '
            . 'Change only the blocks the request is about; the person sees the change in their editor at once and can undo it.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'operations' => [
                    'type' => 'array',
                    'description' => 'The edits, applied in order. Block ids are read on the document as it was before this call.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'action' => [
                                'type' => 'string',
                                'enum' => ['replace', 'insert_after', 'insert_before', 'delete'],
                                'description' => '"replace" rewrites a block (its markdown may hold several blocks); '
                                    . '"insert_after" / "insert_before" add blocks next to one; "delete" removes one.',
                            ],
                            'block_id' => [
                                'type' => 'string',
                                'description' => 'The id of the block. For an insertion, "start" or "end" of the document also work.',
                            ],
                            'markdown' => [
                                'type' => 'string',
                                'description' => 'The new content in Markdown: headings (#, ##, ###), paragraphs, lists (-, 1., - [ ]), quotes (>), code fences, tables. Not for "delete".',
                            ],
                            'media' => [
                                'type' => 'string',
                                'description' => 'The id of an image, video, sound or file to show as a media block, after the markdown if any: the id a media tool (generate_image, generate_video, generate_speech, generate_music) returned, or of an item of the person\'s Library. Markdown may then be left out.',
                            ],
                        ],
                        'required' => ['action', 'block_id'],
                    ],
                ],
                'summary' => [
                    'type' => 'string',
                    'description' => 'One short sentence, in the person\'s language, saying what changed. Shown to them next to the change.',
                ],
            ],
            'required' => ['operations', 'summary'],
        ];
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        unset($assistant);

        $documentId = $conversation->getMeta('editor_document_id');
        if (
            $conversation->getMeta('editor_document_context_enabled') === false
            || !is_string($documentId)
            || trim($documentId) === ''
        ) {
            throw new CallException('No editor document is open next to this conversation.');
        }

        try {
            $document = $this->libraryItems->ofId(new Id($documentId));
        } catch (LibraryItemNotFoundException) {
            $document = null;
        }

        if (!$document instanceof DocumentEntity) {
            throw new CallException('This person cannot edit the document: propose the text in the chat instead.');
        }

        return new CallResponse(
            (string) json_encode($this->edit($document, $workspace, $user, $params ?? []), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            new CreditCount(0)
        );
    }

    /**
     * The change itself, for the chat's assistant and for an Agent that keeps a
     * page up to date (e18): with this person's rights, in this workspace; a
     * Routine's change is told apart in the page's history and on its blocks.
     *
     * @return array<string,mixed>
     */
    public function edit(DocumentEntity $document, WorkspaceEntity $workspace, UserEntity $user, array $params, ?string $routine = null): array
    {
        if (
            !$document->getWorkspace()->getId()->equals($workspace->getId())
            || !$this->access->isGranted(Permission::LIBRARY_ITEM_EDIT, $user, $document)
        ) {
            throw new CallException('This person cannot edit the document: propose the text in the chat instead.');
        }

        $value = $this->formatter->ensureEditorValue(
            $document->getEditorValue(),
            $document->getContent()->value ?? ''
        );

        try {
            $result = $this->edits->apply(
                array_values($value['blocks'] ?? []),
                array_values(is_array($params['operations'] ?? null) ? $params['operations'] : []),
                // A media placed in the page: only what this person may read, from this workspace (e12).
                fn (string $itemId): ?array => $this->assets?->mediaBlockData($itemId, $user, $document)
            );
        } catch (InvalidArgumentException $exception) {
            throw new CallException($exception->getMessage(), previous: $exception);
        }

        $editorValue = $this->formatter->normalizeEditorValue([
            'time' => (int) floor(microtime(true) * 1000),
            'blocks' => $result['blocks'],
            'version' => '2.0.0',
        ]);
        // What this person cannot see stays as stored, and nothing they cannot read goes in.
        if ($this->assets !== null) {
            [$editorValue] = $this->assets->keepHidden($editorValue, $document->getEditorValue(), $user, $document);
        }
        $document->setContent(new Content($this->formatter->editorValueToMarkdown($editorValue)));
        $before = $document->getEditorValue()['blocks'] ?? [];
        $document->setEditorValue($editorValue);
        $this->authors->record($document, $before, $user, byAgent: true, routine: $routine);
        $this->revisions->record($document, $user, $routine !== null ? 'routine' : 'agent');
        $this->entityManager->flush();

        return [
            'success' => true,
            'document_id' => (string) $document->getId(),
            'editor_version' => $document->getEditorVersion(),
            'changed_block_ids' => $result['changed'],
            'removed_block_ids' => $result['removed'],
            'summary' => trim((string) ($params['summary'] ?? '')),
            'message' => 'The document was changed in the editor, where the person sees it. '
                . 'Do not repeat its content; say in a sentence what you changed.',
        ];
    }
}
