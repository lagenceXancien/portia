<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\EditorBlockEdits;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Services\EditorAssetAccess;
use Shared\Domain\ValueObjects\Id;
use stdClass;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class EditorDocumentContext extends AbstractTool implements MessageContextToolInterface
{
    public const LOOKUP_KEY = 'editor_document_context';

    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
        private EditorDocumentTaskContext $taskContext,
        private ?LibraryItemAccessControl $access = null,
        private EditorDocumentFormatter $formatter = new EditorDocumentFormatter(),
        private ?EditorAssetAccess $assets = null,
        private ?\Ai\Application\Services\DocumentInstructions $instructions = null,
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
        return 'Retrieves the Avatawork editor document linked to the current conversation, block by block, with the id and Markdown of each.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        // `[]` would encode to a JSON array and Anthropic rejects it. The tool
        // takes no parameter, so the empty object has to be made explicit.
        return [
            'type' => 'object',
            'properties' => new stdClass(),
        ];
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        return 'An Avatawork editor document is linked to this conversation. '
            . 'If document context is enabled and the user asks to analyze, reuse, rewrite, '
            . 'continue, summarize, critique, translate, or compare the document, call the '
            . self::LOOKUP_KEY
            . ' tool first. Use the returned Markdown as context. When the document belongs '
            . 'to a work-folder task, treat the task document as the execution surface and '
            . 'return clean Markdown that the user can add to the task document with the editor '
            . 'insertion controls. ' . self::EDITING;
    }

    /** How the assistant changes the document, shared with the context injected up front. */
    public const EDITING = 'When the person asks for a change in the document itself (write, rewrite, add, '
        . 'shorten, fix, translate, restructure), make it with the ' . EditorDocumentEdit::LOOKUP_KEY
        . ' tool, addressing the blocks by their ids: they see it in their editor at once and can undo it. '
        . 'Change only the blocks the request is about. To answer a question about the document, reply in chat. '
        . 'When can_edit is false, or the tool is not available, propose the text in chat so the person can '
        . 'insert it, replace a selection, or copy it. '
        . 'Follow the document\'s instructions (instructions.page, then instructions.folder; the page wins where they '
        . 'differ) in everything you write or make for it, and never write them into the page: they are for you. '
        . 'A media made for the page (an image, a video, a voice-over, a music) goes where the page talks about '
        . 'it: once the media tool has returned its id, place it with ' . EditorDocumentEdit::LOOKUP_KEY
        . ', an operation with that id as "media", usually insert_after the block it illustrates. A video still '
        . 'being made can be placed at once: the page shows it when it is ready.';

    #[Override]
    public function isAvailableForModel(MessageEntity $message, Model $model): bool
    {
        return true;
    }

    #[Override]
    public function callForMessage(
        MessageEntity $message,
        Model $model,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $conversation = $message->getConversation();

        return $this->answer(
            $conversation,
            $conversation->getWorkspace(),
            $message->getUser() ?? $conversation->getUser(),
            $model,
        );
    }

    /** Without a known model, the one that may read the least. */
    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        return $this->answer($conversation, $workspace, $user, new Model());
    }

    private function answer(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        Model $model,
    ): CallResponse {
        if ($conversation->getMeta('editor_document_context_enabled') === false) {
            return $this->response(['enabled' => false, 'content' => null]);
        }

        $documentId = $conversation->getMeta('editor_document_id');
        if (!is_string($documentId) || trim($documentId) === '') {
            return $this->response(['error' => 'No editor document is linked to this conversation.']);
        }

        try {
            $item = $this->libraryItems->ofId(new Id($documentId));
        } catch (LibraryItemNotFoundException) {
            return $this->response(['error' => 'The linked editor document could not be found.']);
        }

        if (
            !$item instanceof DocumentEntity
            || !$this->taskContext->canReadDocument($user, $workspace, $item)
        ) {
            return $this->response(['error' => 'The linked editor document could not be found.']);
        }

        return $this->response((new InternalDocumentText())->forModel(
            $conversation,
            $model,
            $this->contextFor($item, $workspace, $user),
        ));
    }

    /**
     * The page as this person may read it, block by block with ids: for the
     * chat's assistant, and for an Agent that keeps the page up to date (e18).
     *
     * @return array<string,mixed>
     */
    public function contextFor(DocumentEntity $item, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $value = $this->formatter->ensureEditorValue(
            $item->getEditorValue(),
            $item->getContent()->value ?? ''
        );
        // The agent reads for this person: the Library media they cannot see stay held back.
        if ($this->assets !== null) {
            [$value] = $this->assets->forViewer($value, $user, $item);
        }
        $blocks = [];
        foreach (array_values($value['blocks'] ?? []) as $index => $block) {
            $blocks[] = [
                'id' => EditorBlockEdits::ref($block, $index),
                'type' => $block['type'] ?? 'paragraph',
                'markdown' => $this->formatter->editorValueToMarkdown(['blocks' => [$block]]),
            ] + (isset($block['data']['hint'])
                // A template's empty line: what the person means to write there.
                ? ['hint' => (string) $block['data']['hint']]
                : []) + (in_array($block['type'] ?? '', ['action', 'instructions'], true)
                // The page's tooling (e13, e14): read, kept, written after, never replaced.
                ? [
                    'text' => \Ai\Application\Services\DocumentInstructions::plain((string) ($block['data']['text'] ?? '')),
                    'note' => ($block['type'] === 'action' ? 'An action button of the page.' : 'The page\'s instructions for you.')
                        . ' Keep it: never replace it; write what it asks for after it.',
                ]
                : []);
        }

        $payload = [
            'enabled' => true,
            // What to follow in this page (e13): its own instructions, then its folder's.
            'instructions' => array_filter(
                ($this->instructions ?? new \Ai\Application\Services\DocumentInstructions())->of($item),
                fn (string $value): bool => $value !== ''
            ),
            'document_id' => (string) $item->getId(),
            'title' => $item->getTitle()->value,
            'can_edit' => $this->access?->isGranted(Permission::LIBRARY_ITEM_EDIT, $user, $item) ?? false,
            'blocks' => $blocks,
            'editor_version' => $item->getEditorVersion(),
            'editor_updated_at' => $item->getEditorUpdatedAt()?->format(DATE_ATOM),
        ];

        $taskContext = $this->taskContext->resolve($item, $workspace, $user);
        if ($taskContext !== null) {
            $payload['work_folder_task'] = $taskContext['task'];
            $payload['work_folder_context'] = $taskContext['folder_context'];
        }

        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function response(array $payload): CallResponse
    {
        $content = json_encode(
            $payload,
            JSON_PRETTY_PRINT
            | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return new CallResponse(
            $content === false ? '{"error":"Unable to encode editor document context."}' : $content,
            new CreditCount(0)
        );
    }
}
