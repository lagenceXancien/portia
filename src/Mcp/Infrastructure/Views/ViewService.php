<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Views;

use Ai\Domain\Entities\ConversationEntity;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ToolEntity;
use Mcp\Domain\Entities\ViewEntity;
use Mcp\Domain\Repositories\ViewRepositoryInterface;
use Mcp\Domain\ValueObjects\CallArguments;
use Mcp\Domain\ValueObjects\CallResult;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * Connector interfaces (MCP Apps) in chats: whether they are shown, and the
 * record each shown one is drawn from.
 */
final class ViewService
{
    /** How many interfaces' context the model is given at most. */
    public const MAX_CONTEXTS = 3;

    public function __construct(
        private readonly ViewRepositoryInterface $views,
        private readonly ConnectorPolicy $policy,
    ) {
    }

    /** Whether connector interfaces are shown at all. */
    public function enabled(): bool
    {
        return $this->policy->showsInterfaces();
    }

    /** Whether this tool's result is drawn in its own interface. */
    public function shows(ToolEntity $tool): bool
    {
        return $this->enabled() && $tool->getUiResourceUri()->isDeclared();
    }

    /**
     * Keep a call's result for its interface.
     *
     * Written at once rather than with the rest of the request: the browser
     * asks for the view as soon as the result reaches it, while the reply is
     * still being generated.
     *
     * @param array<string,mixed> $arguments
     * @param array<string,mixed> $result The raw CallToolResult.
     * @return ViewEntity|null Null when the result is too large to keep, so
     *  the interface cannot be drawn.
     */
    public function record(
        ConversationEntity $conversation,
        ToolEntity $tool,
        array $arguments,
        array $result,
    ): ?ViewEntity {
        try {
            $view = new ViewEntity(
                $conversation,
                $tool,
                new CallArguments($arguments),
                new CallResult($result)
            );
        } catch (InvalidValueException) {
            return null;
        }

        $this->views->add($view);
        $this->views->flush();

        return $view;
    }

    /**
     * Interfaces in the conversation that have told the model something,
     * newest first.
     *
     * @return list<ViewEntity>
     */
    public function contexts(ConversationEntity $conversation): array
    {
        return $this->policy->showsInterfaces()
            ? $this->views->withContext($conversation, self::MAX_CONTEXTS)
            : [];
    }
}
