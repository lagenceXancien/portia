<?php

declare(strict_types=1);

namespace Tests\Support;

use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Application\TreeImport\SharePointTreeGatewayInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A library that exists in memory only: the bindings made on it, for the
 * tests of the tree association.
 */
final class InMemorySharePointTreeGateway implements SharePointTreeGatewayInterface
{
    public SharePointSiteConnectionEntity $site;

    public SharePointDriveSelectionEntity $drive;

    /** @var list<SharePointBindingEntity> */
    public array $bindings = [];

    public function __construct(WorkspaceEntity $workspace)
    {
        $tenant = new MicrosoftTenantId('11111111-1111-4111-8111-111111111111');
        $connection = new MicrosoftTenantConnectionEntity($workspace, $tenant);
        $connection->activate();
        $urls = new SharePointUrlPolicy();
        $this->site = new SharePointSiteConnectionEntity(
            $workspace,
            $connection,
            'tenant.sharepoint.com,site,web',
            'https://tenant.sharepoint.com/sites/team',
            $urls,
        );
        $this->site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $this->drive = new SharePointDriveSelectionEntity(
            $this->site,
            'drive-id',
            'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents',
            $urls,
        );
    }

    /** A binding that exists before the run, as the test folder bound to the root does. */
    public function alreadyBound(WorkFolderEntity $folder, string $path, bool $includeSubfolders): SharePointBindingEntity
    {
        $binding = new SharePointBindingEntity(
            $folder,
            $this->site,
            $this->drive,
            'item-' . substr(sha1($path), 0, 8),
            $path,
            includeSubfolders: $includeSubfolders,
        );
        $this->bindings[] = $binding;

        return $binding;
    }

    public function existingBindings(): array
    {
        return $this->bindings;
    }

    public function bind(WorkFolderEntity $folder, string $itemId, string $sharePointPath): SharePointBindingEntity
    {
        $binding = new SharePointBindingEntity(
            $folder,
            $this->site,
            $this->drive,
            $itemId,
            $sharePointPath,
            includeSubfolders: false,
        );
        $this->bindings[] = $binding;

        return $binding;
    }
}
