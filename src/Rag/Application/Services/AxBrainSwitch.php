<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Easy\Container\Attributes\Inject;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagProvider;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The two switches of AX Brain (AX Brain and SharePoint, lot 1): the
 * platform's, held by the administration, and the workspace's, held by its
 * owner. SharePoint screens and buttons show only when both are on.
 */
final class AxBrainSwitch
{
    public function __construct(
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private WorkspaceKnowledgePolicyService $policy,
        #[Inject('option.microsoft.graph.is_enabled')]
        private ?bool $sharePointEnabled = null,
    ) {
    }

    /**
     * Whether the administration lets this workspace use AX Brain with
     * SharePoint, and why not otherwise.
     *
     * @return array{enabled: bool, reason: ?string}
     */
    public function platform(WorkspaceEntity $workspace): array
    {
        if ($this->sharePointEnabled !== true) {
            return ['enabled' => false, 'reason' => 'SHAREPOINT_DISABLED'];
        }
        if (!class_exists(\Avatawork\AxBrain\SearchWorkspaceKnowledge::class)) {
            return ['enabled' => false, 'reason' => 'AX_BRAIN_PLUGIN_MISSING'];
        }
        $reason = $this->policy->workspaceReason($workspace);

        return ['enabled' => $reason === null, 'reason' => $reason];
    }

    /** Whether the owner turned AX Brain on for this workspace. */
    public function workspace(WorkspaceEntity $workspace): bool
    {
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);

        return $connection !== null && $connection->isEnabled();
    }

    /**
     * Both switches as the pages read them.
     *
     * @return array{platform: bool, reason: ?string, workspace: bool, active: bool}
     */
    public function flags(WorkspaceEntity $workspace): array
    {
        $platform = $this->platform($workspace);
        $enabled = $platform['enabled'] && $this->workspace($workspace);

        return [
            'platform' => $platform['enabled'],
            'reason' => $platform['reason'],
            'workspace' => $this->workspace($workspace),
            'active' => $enabled,
        ];
    }
}
