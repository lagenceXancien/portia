<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use AgentWork\Application\AgentReminders;
use AgentWork\Domain\MissionException;
use Ai\Application\Services\Context\LocalTime;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\MessageContextToolInterface;
use Billing\Domain\ValueObjects\CreditCount;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** « Rappelle-moi demain à 9 h », said to the Chat: the same reminders as an Agent's, listed on the Routines page. */
final class RemindTool implements MessageContextToolInterface
{
    public const KEY = 'remind_person';

    public function __construct(private AgentReminders $reminders)
    {
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function isAvailableForModel(MessageEntity $message, Model $model): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return 'Schedules a reminder for the person: at that time Portia tells them in their notifications, by e-mail '
            . 'and in this conversation. Nothing else happens then: for work to be done at that time, use '
            . 'schedule_agent. With "cancel", cancels one; with no argument, lists those still to come. Say it is '
            . 'scheduled only when the result says so, with its date and time.';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'text' => ['type' => 'string', 'description' => 'What to remind, in the person\'s language.'],
                'at' => ['type' => 'string', 'description' => 'The person\'s local date and time, YYYY-MM-DDTHH:MM.'],
                'repeat' => [
                    'type' => 'string', 'enum' => AgentReminders::REPEATS,
                    'description' => 'Only when they want it again and again.',
                ],
                'cancel' => ['type' => 'string', 'description' => 'The id of the reminder to cancel.'],
            ],
            'required' => [],
        ];
    }

    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        return self::answer(['status' => 'unavailable', 'reason' => 'message_context_required']);
    }

    public function callForMessage(
        MessageEntity $message,
        Model $model,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $asked = $message->getPersonMessage();
        $conversation = $message->getConversation();
        $workspace = (string) $conversation->getWorkspace()->getId();
        $person = (string) ($asked->getUser() ?? $conversation->getUser())->getId();
        $input = array_filter($params ?? [], static fn (mixed $value): bool => $value !== null && $value !== '');
        try {
            return self::answer(match (true) {
                isset($input['cancel']) => $this->reminders->cancel($workspace, $person, (string) $input['cancel']),
                !isset($input['text']) && !isset($input['at']) => [
                    'reminders' => $this->reminders->of($workspace, $person),
                ],
                default => $this->reminders->plan($workspace, $person, $input, $asked->getMeta(LocalTime::META), [
                    'conversation_id' => (string) $conversation->getId(),
                ], 'chat-reminder:' . $asked->getId() . ':' . hash('sha256', (string) json_encode($input))),
            });
        } catch (MissionException $error) {
            return self::answer(['status' => 'refused', 'reason' => $error->reason, 'detail' => $error->detail]);
        }
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }

    private static function answer(array $result): CallResponse
    {
        return new CallResponse(
            (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            new CreditCount(0),
        );
    }
}
