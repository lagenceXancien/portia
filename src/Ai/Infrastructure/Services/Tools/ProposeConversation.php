<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\LinkedConversationStarter;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Easy\Container\Attributes\Inject;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Linked conversations (16/12): a request with nothing to do with the
 * conversation it lands in gets a card first — « New conversation » or
 * « Continue here » — as in Claude Code Desktop.
 *
 * Resolved by the user like {@see AskQuestions}. « Continue here » resumes the
 * turn; « New conversation » goes through the dismiss route (nothing more is
 * generated here) and starts a child conversation on the model's brief. The
 * child carries its mother's id in its meta, which is what files it under the
 * mother in the sidebar and lets the card follow it.
 */
class ProposeConversation extends AbstractTool implements
    InteractiveToolInterface,
    MessageAvailabilityToolInterface
{
    public const LOOKUP_KEY = 'propose_conversation';

    /** Meta key on the child: the mother conversation's id. */
    public const PARENT_META = LinkedConversationStarter::PARENT_META;

    /** The same switch as the clarifying questions: both are a card that pauses the turn on the person's choice. */
    public function __construct(
        private LinkedConversationStarter $starter,
        #[Inject('option.features.tools.ask_questions.is_enabled')]
        private ?bool $isEnabled = null,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled;
    }

    /**
     * Only once the conversation has something the new request can be
     * unrelated to, and only in a plain chat: a temporary chat leaves nothing
     * behind, and a studio, Coach or meeting chat is tied to what it serves.
     */
    #[Override]
    public function isAvailableFor(MessageEntity $message): bool
    {
        $conversation = $message->getConversation();

        return $message->getParent() !== null
            && !$conversation->isTemporary()
            && !$conversation->hasMeta('brainstorm_module')
            && !$conversation->hasMeta('coach_runtime')
            && !$conversation->hasMeta(MeetingTranscript::META);
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Offers the user to move a new, unrelated request into a '
            . 'separate conversation, before doing anything about it. The user '
            . 'picks « New conversation » or « Continue here ». Call it only '
            . 'when the latest message starts a new task with no link to what '
            . 'this conversation has been about.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => [
                    'type' => 'string',
                    'description' => 'Title of the new conversation, three to '
                        . 'six words, in the language of the conversation.',
                ],
                'brief' => [
                    'type' => 'string',
                    'description' => 'The first message of the new '
                        . 'conversation, written as the user asking: their '
                        . 'request in full, plus any detail from this '
                        . 'conversation it needs. It must stand on its own, '
                        . 'since the new conversation cannot see this one.',
                ],
            ],
            'required' => ['title', 'brief'],
        ];
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string {
        return <<<TXT
        SEPARATE CONVERSATIONS: When the user's latest message starts a new
        task that has nothing to do with what this conversation has been about,
        call propose_conversation before doing anything else, with no text
        before the call: the card asks the user whether to open a new
        conversation or continue here.

        Call it only for a genuinely unrelated subject — for example a
        conversation about a marketing plan, then « write me a recipe for
        lemon cake ». Never call it for anything that continues this
        conversation: a follow-up, a correction, a question about what was
        said, a new version of the same work, or « go ahead », « do it »,
        « yes ». When in doubt, do not call it and answer here.

        If the result says the user chose to continue here, answer their
        request in this conversation right away, without mentioning the card,
        and do not offer a new conversation for it again.
        TXT;
    }

    #[Override]
    public function normalizeAnswer(
        ConversationEntity $conversation,
        ToolPart $call,
        array $answers,
    ): array {
        $brief = trim((string) ($call->params['brief'] ?? ''));
        $model = self::modelFor($conversation, $answers);

        if (($answers['choice'] ?? null) !== 'new') {
            return self::here('The user chose to continue in this conversation. Answer their request here now.');
        }

        if ($brief === '' || $model === '') {
            return self::here('No new conversation could be started.');
        }

        $title = trim((string) ($call->params['title'] ?? ''));
        $child = $this->starter->start($conversation, $title, $brief, $model);

        return [
            'choice' => 'new',
            'conversation_id' => (string) $child->getId(),
            'title' => $title,
            'model' => $model,
            'note' => 'The user moved this request to a separate conversation. '
                . 'Do not answer it here.',
        ];
    }

    /** @return array<string,string> */
    private static function here(string $note): array
    {
        return ['choice' => 'here', 'note' => $note];
    }

    /** The model the page runs on, else the one this conversation last answered with. @param array<string,mixed> $answers */
    private static function modelFor(ConversationEntity $conversation, array $answers): string
    {
        $posted = $answers['model'] ?? null;

        return is_string($posted) && $posted !== ''
            ? $posted
            : (string) $conversation->getLastMessage()?->getModel()->value;
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        throw new CallException(
            self::LOOKUP_KEY . ' is resolved by the user and must not be '
                . 'called by the agent loop.'
        );
    }
}
