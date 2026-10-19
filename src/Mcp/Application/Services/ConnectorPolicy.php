<?php

declare(strict_types=1);

namespace Mcp\Application\Services;

use Billing\Domain\ValueObjects\PlanConfig;
use Easy\Container\Attributes\Inject;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\ValueObjects\ConnectorScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Who may use which connectors: the one place the administrator's switch,
 * the plan and the user's own choice are combined.
 *
 * Three gates, all required, as for every other chat capability: the
 * feature switched on for the site, included in the workspace's plan, and
 * not turned off by the user. Past those, each connector must be allowed:
 * a catalogue one by the plan's allowlist, a custom one by the plan's
 * custom connector cap not being zero.
 */
final class ConnectorPolicy
{
    public function __construct(
        private readonly ConnectorRepositoryInterface $connectors,
        #[Inject('option.features.tools.connectors.is_enabled')]
        private readonly ?bool $isEnabled = null,
        #[Inject('option.features.tools.connectors.show_interfaces')]
        private readonly ?bool $showInterfaces = null,
    ) {
    }

    /**
     * Whether a connector tool's own interface (an MCP App) is shown in the
     * chat. On unless the administrator switched it off; off, the model is
     * told to present such results itself.
     */
    public function showsInterfaces(): bool
    {
        return $this->showInterfaces !== false;
    }

    /** Whether connectors are available to this user at all. */
    public function isAvailable(WorkspaceEntity $workspace, ?UserEntity $user = null): bool
    {
        $config = $this->config($workspace);

        if (!$this->isEnabled || !$config || !($config->tools['connectors'] ?? false)) {
            return false;
        }

        return !$user || !in_array('connectors', $user->getPreferences()->disabledTools, true);
    }

    /** Whether this workspace may use this connector. */
    public function allows(WorkspaceEntity $workspace, ConnectorEntity $connector): bool
    {
        $config = $this->config($workspace);

        if (!$config || !$connector->isEnabled()) {
            return false;
        }

        if ($connector->isCatalogue()) {
            return $config->connectors->allowsCatalogue((string) $connector->getSlug()->value);
        }

        $owner = $connector->getWorkspace();

        return $config->connectors->allowsCustom()
            && $owner !== null
            && $owner->getId()->equals($workspace->getId());
    }

    /** Whether the workspace may add another server by URL. */
    public function canAddCustom(WorkspaceEntity $workspace): bool
    {
        $config = $this->config($workspace);

        if (!$config || !$this->isAvailable($workspace)) {
            return false;
        }

        // Null is unlimited; zero allows none.
        $cap = $config->connectors->customCap;

        return $cap === null || $this->customCount($workspace) < $cap;
    }

    /** How many servers the workspace has added by URL. */
    public function customCount(WorkspaceEntity $workspace): int
    {
        return $this->connectors
            ->filterByScope(ConnectorScope::WORKSPACE)
            ->filterByWorkspace($workspace)
            ->count();
    }

    private function config(WorkspaceEntity $workspace): ?PlanConfig
    {
        return $workspace->getSubscription()?->getPlan()->getConfig();
    }
}
