<?php

declare(strict_types=1);

namespace Microsoft\Application\Governance;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SelectedGrantState;

final class MicrosoftConfigurationDriftDetector
{
    public function __construct(private MicrosoftSelectedGrantRepositoryInterface $grants)
    {
    }
    /** @return list<string> */
    public function detect(MicrosoftTenantConnectionEntity $connection): array
    {
        $drift = [];
        if ($connection->getDelegatedClientId() === null || $connection->getServiceClientId() === null) {
            $drift[] = 'application_registration_missing';
        }
        foreach ($this->grants->listForWorkspaceConnection($connection->getWorkspace()->getId(), $connection->getId()) as $grant) {
            if ($grant->getState() !== SelectedGrantState::VERIFIED) {
                $drift[] = 'selected_grant_unverified';
            }
            if ($grant->getMode() === GraphAccessMode::SERVICE && $grant->getRequiredRole() !== SelectedGrantRole::READ) {
                $drift[] = 'service_write_permission_forbidden';
            }
            if ($grant->getMode() === GraphAccessMode::DELEGATED && $grant->getRequiredRole() !== SelectedGrantRole::WRITE) {
                $drift[] = 'delegated_role_drift';
            }
        }
        return array_values(array_unique($drift));
    }
}
