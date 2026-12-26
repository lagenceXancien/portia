<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use AgentWork\Application\AgentSchedules;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\MessageContextToolInterface;
use Billing\Domain\ValueObjects\CreditCount;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Refais ça chaque lundi » : le LLM du chat propose un automatisme. Il ne
 * l'active jamais ; la personne le fait sur la carte de sa réponse.
 */
final class ScheduleAgentTool implements MessageContextToolInterface
{
    public const KEY = 'schedule_agent';

    /** @param list<array{id:string,name:string}> $agents */
    public function __construct(private AgentToolProvider $provider, private array $agents) {}

    public function isEnabled(): bool
    {
        return $this->agents !== [];
    }

    public function isAvailableForModel(MessageEntity $message, Model $model): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return 'Proposes a scheduled automation: an Agent will do a piece of work at a given time, once or again and '
            . 'again (every hour, day, working day, week…), without the person; each run opens its own '
            . 'conversation, listed on the Routines page. '
            . 'Use it only when the person asks for something to be repeated or done later ("every Monday", '
            . '"each morning", "do it tomorrow at 9"). To only remind the person, use remind_person. '
            . 'It only prepares a proposal: the person activates it with the button on the card. '
            . 'Asked from the chat of a document, each run writes what is new in that document, as a dated section.';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'agent_id' => [
                    'type' => 'string',
                    'description' => 'The Agent that fits the work, from the list in your instructions.',
                    'enum' => array_column($this->agents, 'id'),
                ],
                'task' => [
                    'type' => 'string',
                    'description' => 'A self-contained brief for each run, in the person\'s language.',
                ],
                'label' => [
                    'type' => 'string',
                    'description' => 'A short name for the automation, e.g. "Rapport IA du lundi".',
                ],
                'every' => [
                    'type' => 'string',
                    'enum' => AgentSchedules::PROPOSED,
                    'description' => 'How often it runs; « once » for a single time. '
                        . 'A quarter is a calendar one: the day of January, '
                        . 'April, July, October, or the last day of the quarter (March, June, September, December).',
                ],
                'first_run' => [
                    'type' => 'string',
                    'description' => 'Local date and time of the first run, YYYY-MM-DDTHH:MM (e.g. next Monday 09:00). '
                        . 'For a weekly run it also sets the weekday; for a monthly or quarterly one, the day '
                        . 'of the month (past the 28th: the month\'s last day).',
                ],
                'until' => [
                    'type' => 'string',
                    'description' => 'Only when the person gave an end: the last day, YYYY-MM-DD, at most one year. '
                        . 'Never choose one yourself; without it, the automation runs for 90 days.',
                ],
                'budget_credits' => [
                    'type' => 'number',
                    'exclusiveMinimum' => 0,
                    'description' => 'Only when the person gave a budget in credits: the most EACH run may spend. '
                        . 'Never invent one; without it, the estimate of one run becomes the limit.',
                ],
            ],
            'required' => ['agent_id', 'task', 'every', 'first_run'],
        ];
    }

    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        // Every chat loop hands over the message; without it the person's
        // chosen mode would be unknown, so nothing is launched.
        return new CallResponse('{"status":"unavailable","reason":"message_context_required"}', new CreditCount(0));
    }

    public function callForMessage(
        MessageEntity $message,
        Model $model,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        return new CallResponse(
            json_encode($this->provider->schedule($message, $params ?? []), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            new CreditCount(0)
        );
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }
}
