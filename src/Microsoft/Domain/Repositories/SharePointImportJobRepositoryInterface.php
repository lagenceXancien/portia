<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Domain\Entities\SharePointImportJobEntity;
use Microsoft\Domain\ValueObjects\SharePointImportState;
use Shared\Domain\ValueObjects\Id;

interface SharePointImportJobRepositoryInterface
{
    public function add(SharePointImportJobEntity $job): void;
    public function findForWorkspaceAndId(Id $workspaceId, Id $id): ?SharePointImportJobEntity;
    public function findForWorkspaceAndIdempotency(Id $workspaceId, string $key): ?SharePointImportJobEntity;
    public function findProcessable(Id $id): ?SharePointImportJobEntity;
    public function findById(Id $id): ?SharePointImportJobEntity;
    /** @return list<SharePointImportJobEntity> */
    public function listProcessable(int $limit): array;
    /** @return list<SharePointImportJobEntity> */
    public function listInterruptedBefore(\DateTimeImmutable $cutoff, int $limit): array;
    public function countActiveForWorkspace(Id $workspaceId): int;
    /** Called under a short write lock on the selected drive. */
    public function hasProcessingForDriveItem(Id $workspaceId, Id $driveId, string $itemId, Id $exceptJobId): bool;
    public function countActiveForTenant(string $tenantId): int;
    /** @return list<SharePointImportJobEntity> */
    public function listForWorkspaceAndState(Id $workspaceId, SharePointImportState $state, int $limit): array;
    /** @return list<SharePointImportJobEntity> */
    public function listActiveForWorkspaceSite(Id $workspaceId, Id $siteId, int $limit = 100): array;
    /** @return list<SharePointImportJobEntity> */
    public function listForBinding(Id $workspaceId, Id $bindingId, int $limit = 2000): array;
}
