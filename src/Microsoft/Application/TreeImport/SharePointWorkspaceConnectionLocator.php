<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Finds, in the database, the site and library a tree names, already
 * connected in the workspace, and the Microsoft identity of the operator
 * there: the import never connects anything itself.
 */
final class SharePointWorkspaceConnectionLocator
{
    public function __construct(
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointDriveSelectionRepositoryInterface $drives,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
    ) {
    }

    /** @throws RuntimeException when something the tree needs is not connected */
    public function locate(TreeDefinition $tree, WorkspaceEntity $workspace, UserEntity $operator): SharePointTarget
    {
        $site = $this->site($tree->site, $workspace);
        $connection = $site->getConnection();
        $clientId = $connection->getDelegatedClientId();
        if ($clientId === null || !$connection->isActive()) {
            throw new RuntimeException('The Microsoft connection of the site has no active delegated application.');
        }
        $drive = $this->drives->findForWorkspaceSite($workspace->getId(), $site);
        if ($drive === null) {
            throw new RuntimeException(
                'No library is selected for the site ' . $site->getWebUrl() . ' in the workspace.',
            );
        }
        if ($tree->drive !== '' && !hash_equals($drive->getDriveId(), $tree->drive)) {
            throw new RuntimeException(sprintf(
                'The tree names the library %s but the workspace has selected "%s" (%s) for this site.',
                $tree->drive,
                $drive->getDisplayName(),
                $drive->getDriveId(),
            ));
        }
        $identity = $this->identities
            ->findForWorkspaceConnectionAndUser($workspace->getId(), $connection, $operator);
        if ($identity === null || !$identity->isActive()) {
            throw new RuntimeException(sprintf(
                'The account %s has no active Microsoft identity in this workspace: link it first.',
                $operator->getEmail()->value,
            ));
        }
        $context = new GraphSecurityContext(
            $workspace->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $clientId,
            GraphAccessMode::DELEGATED,
            'tree_import',
            $identity->getObjectId(),
        );

        return new SharePointTarget($site, $drive, $context);
    }

    private function site(string $wanted, WorkspaceEntity $workspace): SharePointSiteConnectionEntity
    {
        $candidates = [];
        foreach ($this->connections->listForWorkspace($workspace->getId()) as $connection) {
            foreach ($this->sites->listForWorkspaceConnection($workspace->getId(), $connection) as $site) {
                if ($site instanceof SharePointSiteConnectionEntity && $this->matches($site, $wanted)) {
                    $candidates[] = $site;
                }
            }
        }
        if (count($candidates) !== 1) {
            throw new RuntimeException($candidates === []
                ? 'No connected SharePoint site matches "' . $wanted . '" in the workspace.'
                : 'Several connected SharePoint sites match "' . $wanted . '": name the site by its URL or id.');
        }

        return $candidates[0];
    }

    private function matches(SharePointSiteConnectionEntity $site, string $wanted): bool
    {
        if ($wanted === '') {
            return true;
        }
        $normalize = static fn (string $value): string => rtrim(mb_strtolower(trim($value)), '/');

        return $normalize($site->getSiteId()) === $normalize($wanted)
            || $normalize($site->getWebUrl()) === $normalize($wanted);
    }
}
