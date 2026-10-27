<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Opens a followed library for the tree association: the site must be
 * active, the organization must have its delegated application, and the
 * operator must have linked a Microsoft account in the workspace, since
 * SharePoint is read and bound with that person's rights.
 */
final class SharePointTreeTargets
{
    public function __construct(private MicrosoftWorkspaceIdentityRepositoryInterface $identities)
    {
    }

    /** @throws TreeImportRefusedException when the library cannot be read as this person */
    public function open(
        SharePointDriveSelectionEntity $drive,
        WorkspaceEntity $workspace,
        UserEntity $operator,
    ): SharePointTarget {
        $site = $drive->getSite();
        $connection = $site->getConnection();
        $clientId = $connection->getDelegatedClientId();
        if ($clientId === null || !$connection->isActive() || !$site->isActive()) {
            throw new TreeImportRefusedException(TreeImportRefusedException::SITE_UNAVAILABLE);
        }
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $connection, $operator);
        if ($identity === null || !$identity->isActive()) {
            throw new TreeImportRefusedException(TreeImportRefusedException::DELEGATED_IDENTITY_REQUIRED);
        }

        return new SharePointTarget($drive, new GraphSecurityContext(
            $workspace->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $clientId,
            GraphAccessMode::DELEGATED,
            'tree_import',
            $identity->getObjectId(),
        ));
    }
}
