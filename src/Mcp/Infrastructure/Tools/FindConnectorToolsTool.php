<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Tools;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\ToolListChangingInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Closure;
use Override;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Offered when a member's connections hold more tools than one message carries (25/12): the model looks for the
 * missing one itself. It used to ask the person to name the service again.
 */
final class FindConnectorToolsTool implements ToolListChangingInterface
{
    public const LOOKUP_KEY = 'find_connector_tools';

    /** @param Closure(string): string $find what was found, already added to this message's tools */
    public function __construct(private readonly Closure $find)
    {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Find a tool of the user\'s connected services that is not among your tools yet. What matches is added '
            . 'to your tools, ready to call. Use it before saying that a connected service cannot do something.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'description' => 'The service and what to do, in the words a tool would be named with, usually '
                        . 'English: "linear create issue".',
                ],
            ],
            'required' => ['query'],
        ];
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
        return new CallResponse(($this->find)((string) ($params['query'] ?? '')), new CreditCount(0));
    }
}
