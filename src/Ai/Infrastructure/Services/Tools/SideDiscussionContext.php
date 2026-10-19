<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\AiContextAccessService;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use Shared\Domain\ValueObjects\Id;
use stdClass;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The conversation a side discussion branched from.
 *
 * A side discussion opened from a text selection is about something said
 * elsewhere. Without this the assistant sees only the selected passage and
 * answers as if the exchange had no history — which is what made « traduis en
 * français » on a one-line quote come back asking what to translate.
 *
 * Gated on conversation meta exactly like EditorDocumentContext: it exists only
 * for conversations carrying `brainstorm_context_id`.
 */
class SideDiscussionContext extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'side_discussion_context';

    /** Enough to situate the discussion, not the whole transcript. */
    private const MAX_MESSAGES = 12;

    /** Long answers are truncated: the point is the thread, not every word. */
    private const MAX_CHARS_PER_MESSAGE = 1200;

    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
        private AiContextAccessService $contextAccess,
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
        return 'Retrieves the recent messages of the conversation this side discussion was started from.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        // An empty PHP array encodes to `[]`, and Anthropic rejects the call
        // with « input_schema.properties: Input should be an object ». The tool
        // takes no parameter, so the object has to be made explicit.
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
        return 'This is a side discussion started from another conversation. '
            . 'Its recent messages are the background for everything the user asks here. '
            . 'Treat any quoted passage as an extract of that conversation, and act on it '
            . 'directly rather than asking the user to repeat it.';
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        unset($assistant, $params);

        $sourceId = $conversation->getMeta('brainstorm_context_id');

        if (!is_string($sourceId) || trim($sourceId) === '') {
            return $this->response(['error' => 'This conversation is not a side discussion.']);
        }

        try {
            $source = $this->libraryItems->ofId(new Id(trim($sourceId)));
        } catch (\Throwable) {
            return $this->response(['error' => 'The source conversation could not be found.']);
        }

        if (
            !$source instanceof ConversationEntity
            || !$this->contextAccess->canReadConversation($user, $workspace, $source)
        ) {
            return $this->response(['error' => 'The source conversation could not be found.']);
        }

        return $this->response([
            'title' => $source->getTitle()->value,
            'messages' => $this->recentMessages($source),
        ]);
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    private function recentMessages(ConversationEntity $source): array
    {
        $all = [];

        foreach ($source->getMessages() as $message) {
            if (!$message instanceof MessageEntity) {
                continue;
            }

            $text = trim((string) $message->getText());

            if ($text === '') {
                continue;
            }

            $all[] = [
                'role' => $message->getRole()->value,
                'content' => mb_strimwidth($text, 0, self::MAX_CHARS_PER_MESSAGE, '…'),
            ];
        }

        // The tail is what the discussion branched from.
        return array_slice($all, -self::MAX_MESSAGES);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function response(array $payload): CallResponse
    {
        return new CallResponse(
            (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            new CreditCount(0)
        );
    }
}
