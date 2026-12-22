<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Tools;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\Tools\LastingApproval;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Mcp\Domain\ValueObjects\Permission;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A connector tool the user approves before it runs -- one whose
 * permission is "ask".
 *
 * Interactive, so the agent loop never runs it: when the model calls it,
 * the turn parks with the call and its arguments on screen. The user's
 * decision arrives through {@see normalizeAnswer()}, whose return value
 * becomes the call's result -- which is why an approved call is made right
 * there, and why a declined one returns a refusal the model can read.
 *
 * Offered under the same key and with the same definitions as the tool it
 * wraps; only the class differs, decided per message by the provider.
 */
final class McpApprovalTool extends McpTool implements InteractiveToolInterface
{
    public const ALLOW_ONCE = 'allow_once';
    public const ALLOW_ALWAYS = 'always';
    public const DENY = 'deny';

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        throw new CallException(
            'This connector tool runs only once the user approves it.'
        );
    }

    /**
     * @param array<string,mixed> $answers {"decision": "allow_once" |
     *  "always" | "deny"}, or {"declined": true} when the card is dismissed.
     *  Anything else is a refusal: a client cannot invent a way to approve.
     */
    #[Override]
    public function normalizeAnswer(
        ConversationEntity $conversation,
        ToolPart $call,
        array $answers,
    ): array {
        $connection = $this->tool->getConnection();
        $decision = ($answers['declined'] ?? false) === true
            ? self::DENY
            : ($answers['decision'] ?? null);

        // A connection acts as its owner, so only its owner's conversation
        // can approve a call on it.
        if (!$conversation->getUser()->getId()->equals($connection->getUser()->getId())) {
            return [
                'approved' => false,
                'message' => 'This connector belongs to another user, so the call was not made.',
            ];
        }

        if (!in_array($decision, [self::ALLOW_ONCE, self::ALLOW_ALWAYS], true)) {
            return [
                'approved' => false,
                'decision' => self::DENY,
                'message' => 'The user declined this call, so it was not made. '
                    . 'Do not try it again; continue without it, or ask the user '
                    . 'what they would like instead.',
            ];
        }

        $lasting = (new LastingApproval())->allows((string) $this->tool->getRemoteName()->value, $call->params);
        if ($decision === self::ALLOW_ALWAYS && !$lasting) {
            $decision = self::ALLOW_ONCE;
        }

        if ($decision === self::ALLOW_ALWAYS) {
            // Saved with the answer; later calls run without asking.
            $this->tool->setPermission(Permission::ALWAYS);
        }

        // The arguments the user saw on the card, not anything sent back.
        $params = $call->params;

        try {
            return [
                'approved' => true,
                'decision' => $decision,
                'result' => $this->invoke($conversation, $params),
            ];
        } catch (CallException $e) {
            return [
                'approved' => true,
                'decision' => $decision,
                'error' => $e->getMessage(),
            ];
        }
    }
}
