<?php

declare(strict_types=1);

namespace Composio\Infrastructure\Tools;

use Ai\Application\Services\Tools\ToolExecutionContext;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\Tools\LastingApproval;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A Composio action the person approves before it runs (k07): an action
 * that writes, left at "ask". The turn parks on it and the chat shows the
 * 5.1 connector card -- Allow once, Always allow, Deny -- exactly as for a
 * connector tool. The call made is the one the card showed.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the tool contract alone brings most of these types
 */
final class ComposioApprovalTool implements InteractiveToolInterface
{
    public const ALLOW_ONCE = 'allow_once';
    public const ALLOW_ALWAYS = 'always';
    public const DENY = 'deny';

    public function __construct(
        private ComposioTool $action,
        private ComposioConnectionEntity $connection,
        private ?\Ai\Application\Services\WorkspaceCreditRecorder $credits = null,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return $this->action->isEnabled();
    }

    #[Override]
    public function getDescription(): string
    {
        return $this->action->getDescription()
            . ' The person approves each call before it runs.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return $this->action->getDefinitions();
    }

    #[Override]
    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        throw new CallException('This action runs only once the person approves it.');
    }

    #[Override]
    public function normalizeAnswer(
        ConversationEntity $conversation,
        ToolPart $call,
        array $answers,
    ): array {
        $decision = ($answers['declined'] ?? false) === true ? self::DENY : ($answers['decision'] ?? null);

        // The account is the person's own: only their conversation approves a call on it.
        if (!$conversation->getUser()->getId()->equals($this->connection->getUser()->getId())) {
            return [
                'approved' => false,
                'message' => 'This account belongs to another person, so the call was not made.',
            ];
        }

        if (!in_array($decision, [self::ALLOW_ONCE, self::ALLOW_ALWAYS], true)) {
            return [
                'approved' => false,
                'decision' => self::DENY,
                'message' => 'The person declined this call, so it was not made. '
                    . 'Do not try it again; continue without it, or ask them what they would like instead.',
            ];
        }

        $lasting = (new LastingApproval())->allows($this->action->getSlug(), $call->params);
        if ($decision === self::ALLOW_ALWAYS && !$lasting) {
            $decision = self::ALLOW_ONCE;
        }

        if ($decision === self::ALLOW_ALWAYS) {
            // Saved with the answer; later calls run without asking.
            $this->connection->setPermission($this->action->getSlug(), ComposioConnectionEntity::ALWAYS, false);
        }

        try {
            $response = $this->action->callInContext(
                new ToolExecutionContext($conversation->getWorkspace(), $conversation->getUser(), conversation: $conversation),
                // The arguments the person saw on the card, not anything sent back.
                $call->params ?? []
            );

            // The answer resumes the turn outside the agent loop, which bills
            // tool calls: an approved action is billed here, like any other.
            $this->credits?->record($conversation->getWorkspace(), $response->cost);

            return ['approved' => true, 'decision' => $decision, 'result' => $response->content];
        } catch (CallException $e) {
            return ['approved' => true, 'decision' => $decision, 'error' => $e->getMessage()];
        }
    }
}
