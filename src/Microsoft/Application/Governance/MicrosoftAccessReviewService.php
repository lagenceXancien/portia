<?php

declare(strict_types=1);

namespace Microsoft\Application\Governance;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;

final class MicrosoftAccessReviewService
{
    public function __construct(
        private MicrosoftGroupRoleBindingRepositoryInterface $groups,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
    ) {
    }

    /** @return array<string,mixed> */
    public function report(MicrosoftTenantConnectionEntity $connection): array
    {
        $workspaceId = $connection->getWorkspace()->getId();
        $mappings = [];
        foreach ($this->groups->forWorkspaceConnection($workspaceId, $connection) as $binding) {
            $mappings[] = [
                'group_ref' => substr(hash('sha256', $binding->getGroupObjectId()->value), 0, 16),
                'role' => $binding->getRole()->value,
            ];
        }
        $identities = $this->identities->listForWorkspaceConnection($workspaceId, $connection->getId());
        return [
            'connection_ref' => substr(hash('sha256', (string) $connection->getId()), 0, 16),
            'tenant_ref' => substr(hash('sha256', $connection->getTenantId()->value), 0, 16),
            'active_identities' => count(array_filter($identities, static fn($identity): bool => $identity->isActive())),
            'group_role_mappings' => $mappings,
            'generated_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
        ];
    }
}
