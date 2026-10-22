<?php

declare(strict_types=1);

namespace Tests\Support;

use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Application\TreeImport\SharePointTreeGatewayInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use RuntimeException;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A library that exists in memory only: known folder paths, the bindings
 * made on it and the sources synchronized, for the tests of the tree import.
 */
final class InMemorySharePointTreeGateway implements SharePointTreeGatewayInterface
{
    public SharePointSiteConnectionEntity $site;

    public SharePointDriveSelectionEntity $drive;

    /** @var list<SharePointBindingEntity> */
    public array $bindings = [];

    /** @var list<SharePointSourceScopeEntity> */
    public array $synchronized = [];

    /** @var array<string, string> Lowercase path to item id */
    private array $folders = [];

    /** @param list<string> $paths The folder paths that exist in the library */
    public function __construct(WorkspaceEntity $workspace, array $paths)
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
        foreach ($paths as $path) {
            $this->folders[$this->normalize($path)] = 'item-' . substr(sha1($path), 0, 8);
        }
    }

    /** A binding that exists before the import, as the test folder bound to the root does. */
    public function alreadyBound(
        WorkFolderEntity $folder,
        string $path,
        bool $includeSubfolders,
    ): SharePointBindingEntity {
        $binding = new SharePointBindingEntity(
            $folder,
            $this->site,
            $this->drive,
            $this->folders[$this->normalize($path)] ?? 'item-root',
            $path,
            includeSubfolders: $includeSubfolders,
        );
        $this->bindings[] = $binding;

        return $binding;
    }

    public function describe(): string
    {
        return 'in-memory library';
    }

    public function folderItemId(string $sharePointPath): string
    {
        return $this->folders[$this->normalize($sharePointPath)]
            ?? throw new RuntimeException('SharePoint folder not found: ' . $sharePointPath);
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

    public function synchronize(SharePointBindingEntity $binding, string $name): SharePointSourceScopeEntity
    {
        $source = new SharePointSourceScopeEntity($binding, $name);
        $this->synchronized[] = $source;

        return $source;
    }

    private function normalize(string $path): string
    {
        return '/' . trim(mb_strtolower($path), '/');
    }
}
