<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\SharePointBindingEntity;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;

interface SharePointBindingRepositoryInterface
{
    public function add(SharePointBindingEntity $binding): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointBindingEntity;
    public function findForWorkspaceWorkFolder(Id $workspaceId, WorkFolderEntity $folder): ?SharePointBindingEntity;
    /** @return list<SharePointBindingEntity> */
    public function listForWorkspaceSite(Id $workspaceId, Id $siteId): array;
}
