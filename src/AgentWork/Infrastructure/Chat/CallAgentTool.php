<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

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
 * « Faire appel à l'Agent » : ce que le LLM du chat appelle quand une
 * demande exige d'agir plutôt que de répondre.
 */
final class CallAgentTool implements MessageContextToolInterface
{
    public const KEY = 'call_agent';

    /** @param list<array{id:string,name:string}> $agents */
    public function __construct(private AgentToolProvider $provider, private array $agents) {}

    /** @return list<array{id:string,name:string}> The Agents this message may hand work to. */
    public function agents(): array
    {
        return $this->agents;
    }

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
        return 'Hands a piece of work to an Agent, which carries it out with its own tools '
            . '(reading documents, writing in a folder, producing a deliverable, acting on connected accounts) '
            . 'and returns its results into this conversation. Use it when the person asks you to DO '
            . 'something that goes beyond answering in the chat: produce a report or document, fill a '
            . 'folder, send or publish something, run a multi-step task. Do not use it for questions, '
            . 'explanations or drafts you can write yourself in your answer.';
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
                    'description' => 'What this Agent has to do, in the person\'s language. The first line names the '
                        . 'work in a few words. The Agent also gets the person\'s message word for word, the '
                        . 'conversation and its files: do not repeat them. Add only what they do not say, such as '
                        . 'its own share when you split the request between several Agents, or what you found out.',
                ],
                'budget_credits' => [
                    'type' => 'number',
                    'exclusiveMinimum' => 0,
                    'description' => 'Only when the person gave a budget in credits for this work: the most the '
                        . 'Agent may spend. Never invent one; without it, the estimate shown on the card becomes the limit.',
                ],
            ],
            'required' => ['agent_id', 'task'],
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
            json_encode($this->provider->run($message, $params ?? []), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            new CreditCount(0)
        );
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }
}
