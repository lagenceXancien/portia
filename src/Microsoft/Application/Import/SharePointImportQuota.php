<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

use DomainException;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;

final class SharePointImportQuota
{
    public function __construct(
        private SharePointImportJobRepositoryInterface $jobs,
        private int $maxActiveWorkspace = 2000,
        private int $maxActiveTenant = 10000,
    ) {
        // This quota protects the persistent backlog. Actual parallelism is owned
        // by the dedicated Temporal worker, not by the scheduler that discovers files.
        $workspace = filter_var(
            env('MICROSOFT_GRAPH_IMPORT_MAX_QUEUE_WORKSPACE') ?: env('MICROSOFT_GRAPH_IMPORT_MAX_ACTIVE_WORKSPACE'),
            FILTER_VALIDATE_INT,
        );
        $tenant = filter_var(
            env('MICROSOFT_GRAPH_IMPORT_MAX_QUEUE_TENANT') ?: env('MICROSOFT_GRAPH_IMPORT_MAX_ACTIVE_TENANT'),
            FILTER_VALIDATE_INT,
        );
        $this->maxActiveWorkspace = is_int($workspace) && $workspace > 0 ? $workspace : $maxActiveWorkspace;
        $this->maxActiveTenant = is_int($tenant) && $tenant > 0 ? $tenant : $maxActiveTenant;
    }

    public function assertCanQueue(SharePointBindingEntity $binding): void
    {
        $workspaceId = $binding->getWorkspace()->getId();
        $tenantId = $binding->getSite()->getConnection()->getTenantId()->value;
        if (
            $this->jobs->countActiveForWorkspace($workspaceId) >= max(1, $this->maxActiveWorkspace)
            || $this->jobs->countActiveForTenant($tenantId) >= max(1, $this->maxActiveTenant)
        ) {
            throw new DomainException('SharePoint import capacity is temporarily exhausted.');
        }
    }
}
