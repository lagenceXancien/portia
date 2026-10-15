<?php

declare(strict_types=1);

namespace Microsoft\Domain\Repositories;

use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Domain\Entities\MicrosoftCapabilityControlEntity;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Shared\Domain\ValueObjects\Id;

interface MicrosoftCapabilityControlRepositoryInterface
{
    public function add(MicrosoftCapabilityControlEntity $control): void;

    /** @return list<MicrosoftCapabilityControlEntity> */
    public function applicable(
        Id $workspaceId,
        MicrosoftTenantId $tenantId,
        Id $connectionId,
        GraphCapability $capability,
    ): array;
}
