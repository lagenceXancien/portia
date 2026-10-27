<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Easy\Container\Attributes\Inject;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use User\Domain\Entities\UserEntity;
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
        private ?MicrosoftTenantConnectionRepositoryInterface $tenants = null,
        private ?MicrosoftWorkspaceIdentityRepositoryInterface $identities = null,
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
    public function flags(WorkspaceEntity $workspace, ?UserEntity $user = null): array
    {
        $platform = $this->platform($workspace);
        $enabled = $platform['enabled'] && $this->workspace($workspace);

        return [
            'platform' => $platform['enabled'],
            'reason' => $platform['reason'],
            'workspace' => $this->workspace($workspace),
            'active' => $enabled,
            // Whether this person has linked a Microsoft account here (lot 4): without it,
            // the folders bound to SharePoint stay out of sight. Null when nothing can be said.
            'microsoft_linked' => $enabled && $user !== null ? $this->linked($workspace, $user) : null,
        ];
    }

    private function linked(WorkspaceEntity $workspace, UserEntity $user): ?bool
    {
        if ($this->tenants === null || $this->identities === null) {
            return null;
        }
        foreach ($this->tenants->listForWorkspace($workspace->getId()) as $connection) {
            if (!$connection->isActive()) {
                continue;
            }
            $identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $connection, $user);

            return $identity !== null && $identity->isActive();
        }

        return null;
    }
}
