<?php

declare(strict_types=1);

namespace Microsoft\Application\Governance;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Rag\Application\Services\AxBrainSwitch;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The AX Brain settings page of a workspace, as its owner reads it (AX
 * Brain and SharePoint, lot 1): the two switches, the Microsoft
 * organization, and every SharePoint site with its state in one word.
 */
final class AxBrainOverview
{
    public function __construct(
        private AxBrainSwitch $switch,
        private AxBrainSiteStates $states,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private MicrosoftSelectedGrantRepositoryInterface $grants,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointDriveSelectionRepositoryInterface $libraries,
    ) {
    }

    /** @return array<string, mixed> */
    public function describe(WorkspaceEntity $workspace): array
    {
        $connection = $this->connection($workspace);
        $sites = [];
        if ($connection !== null) {
            $grants = $this->grants->listForWorkspaceConnection($workspace->getId(), $connection->getId());
            foreach ($this->sites->listForWorkspaceConnection($workspace->getId(), $connection) as $site) {
                $sites[] = $this->states->describe(
                    $site,
                    $grants,
                    $this->libraries->listForWorkspaceSite($workspace->getId(), $site),
                    $connection->isActive(),
                );
            }
        }

        return [
            'switches' => $this->switch->flags($workspace),
            'connection' => $connection === null ? null : [
                'id' => (string) $connection->getId(),
                'state' => $connection->getState()->value,
                'applications' => [
                    'delegated' => $connection->getDelegatedClientId()?->value,
                    'service' => $connection->getServiceClientId()?->value,
                ],
            ],
            'sites' => $sites,
        ];
    }

    /** The organization the page talks about: the active one, else the latest declared. */
    private function connection(WorkspaceEntity $workspace): ?MicrosoftTenantConnectionEntity
    {
        $connections = $this->connections->listForWorkspace($workspace->getId());
        foreach ($connections as $connection) {
            if ($connection->isActive()) {
                return $connection;
            }
        }

        return $connections === [] ? null : $connections[0];
    }
}
