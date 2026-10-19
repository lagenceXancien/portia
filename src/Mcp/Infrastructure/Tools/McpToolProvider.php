<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Tools;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ToolEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Repositories\ToolRepositoryInterface;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\ToolKey;
use Mcp\Infrastructure\Client\ResultRenderer;
use Mcp\Infrastructure\Views\ViewService;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Domain\ValueObjects\SortDirection;

/**
 * Offers the tools of a user's connections with each of their messages.
 *
 * Reads the database only -- never the network -- because it runs on every
 * chat request: a connector that is down costs its tools, not the chat.
 *
 * Whether a call needs the user's approval is decided here, before the
 * model is asked, by choosing the class: "always" gives an McpTool, "ask"
 * an McpApprovalTool, "never" nothing. The agent loops need no change.
 */
final class McpToolProvider implements DynamicToolProviderInterface
{
    /** @var array<string,array<string,ToolInterface>> Per message. */
    private array $offered = [];

    public function __construct(
        private readonly ConnectionRepositoryInterface $connections,
        private readonly ToolRepositoryInterface $tools,
        private readonly ToolBudget $budget,
        private readonly ToolRunner $runner,
        private readonly ResultRenderer $renderer,
        private readonly ViewService $views,
        private readonly ConnectorPolicy $policy,
    ) {
    }

    /**
     * @return array<string,ToolInterface>
     */
    #[Override]
    public function getToolsForMessage(MessageEntity $message): iterable
    {
        $id = (string) $message->getId();

        if (isset($this->offered[$id])) {
            return $this->offered[$id];
        }

        $workspace = $message->getConversation()->getWorkspace();
        $user = $message->getOwner();

        if (!$this->policy->isAvailable($workspace, $user)) {
            return $this->offered[$id] = [];
        }

        $connections = $this->connections
            ->filterByWorkspace($workspace)
            ->filterByUser($user)
            ->sort(SortDirection::ASC);

        $candidates = [];

        /** @var ConnectionEntity $connection */
        foreach ($connections as $connection) {
            if (!$connection->isUsable() || !$this->policy->allows($workspace, $connection->getConnector())) {
                continue;
            }

            $tools = [];

            foreach ($connection->getTools() as $tool) {
                if ($tool->isOfferable()) {
                    $tools[] = $tool;
                }
            }

            $candidates[] = [
                'name' => (string) $connection->getConnector()->getName()->value,
                'tools' => $tools,
            ];
        }

        $offered = [];
        $connected = array_column($candidates, 'name');

        foreach ($this->budget->select($candidates, self::request($message)) as $tool) {
            $offered[$tool->getToolKey()->value] = $this->create(
                $tool,
                $tool->getPermission() === Permission::ASK,
                $offered === [] ? $connected : null
            );
        }

        return $this->offered[$id] = $offered;
    }

    /**
     * With no message in hand, a key is being resolved to resume a turn
     * parked on its approval -- so a usable tool resolves to its approval
     * form whatever its permission is now. The user may have changed it
     * while the card was open; the card still has to be answerable.
     */
    #[Override]
    public function find(string $key): ?ToolInterface
    {
        try {
            $tool = $this->tools->ofKey(new ToolKey($key));
        } catch (InvalidValueException) {
            return null;
        }

        if ($tool === null || !$tool->isOfferable()) {
            return null;
        }

        $connection = $tool->getConnection();

        // A plan downgraded, or the feature switched off, while the card was
        // open: the call can no longer be made, so the turn is released.
        if (
            !$connection->isUsable()
            || !$this->policy->isAvailable($connection->getWorkspace(), $connection->getUser())
            || !$this->policy->allows($connection->getWorkspace(), $connection->getConnector())
        ) {
            return null;
        }

        return $this->create($tool, true);
    }

    #[Override]
    public function owns(string $key): bool
    {
        return ToolKey::looksLikeOne($key);
    }

    /**
     * What the member has been asking: their last few messages, newest
     * first, which decide the tools worth offering this turn.
     */
    private static function request(MessageEntity $message): string
    {
        $texts = [];

        for ($m = $message, $steps = 0; $m !== null && $steps < 6 && count($texts) < 3; $m = $m->getParent(), $steps++) {
            if ($m->getRole() === MessageRole::USER) {
                $texts[] = (string) $m->getText();
            }
        }

        return implode("\n", $texts);
    }

    /**
     * @param null|list<string> $connected The member's connections, for the
     *  one tool that carries the standing instructions; null for the rest.
     */
    private function create(ToolEntity $tool, bool $ask, ?array $connected = null): McpTool
    {
        $class = $ask ? McpApprovalTool::class : McpTool::class;

        return new $class(
            $tool,
            $this->runner,
            $this->renderer,
            $this->views,
            $connected !== null,
            $connected ?? []
        );
    }
}
