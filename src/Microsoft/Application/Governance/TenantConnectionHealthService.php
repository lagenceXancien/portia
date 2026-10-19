<?php

declare(strict_types=1);

namespace Microsoft\Application\Governance;

use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SelectedGrantState;

final class TenantConnectionHealthService
{
    public function __construct(
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private DelegatedCredentialRepositoryInterface $credentials,
        private MicrosoftSelectedGrantRepositoryInterface $grants,
        private SharePointSiteConnectionRepositoryInterface $sites,
    ) {
    }

    /** @return array<string,mixed> */
    public function inspect(MicrosoftTenantConnectionEntity $connection): array
    {
        $workspaceId = $connection->getWorkspace()->getId();
        $grants = $this->grants->listForWorkspaceConnection($workspaceId, $connection->getId());
        $delegatedGrant = false;
        $serviceGrant = false;
        foreach ($grants as $grant) {
            $delegatedGrant = $delegatedGrant || (
                $grant->getMode() === GraphAccessMode::DELEGATED
                && $grant->getRequiredRole() === SelectedGrantRole::WRITE
                && $grant->getState() === SelectedGrantState::VERIFIED
            );
            $serviceGrant = $serviceGrant || (
                $grant->getMode() === GraphAccessMode::SERVICE
                && $grant->getRequiredRole() === SelectedGrantRole::READ
                && $grant->getState() === SelectedGrantState::VERIFIED
            );
        }
        $credentials = $this->credentials->listForWorkspaceConnection($workspaceId, $connection->getId());
        $usableCredential = count(array_filter($credentials, static fn($item): bool => $item->isUsable())) > 0;
        $identities = $this->identities->listForWorkspaceConnection($workspaceId, $connection->getId());
        $activeIdentity = count(array_filter($identities, static fn($item): bool => $item->isActive())) > 0;
        $sites = $this->sites->listForWorkspaceConnection($workspaceId, $connection);
        $activeSite = count(array_filter($sites, static fn($site): bool => $site->isActive())) > 0;
        $actions = [];
        if (!$activeIdentity) {
            $actions[] = 'verify_sso_identity';
        }
        if (!$usableCredential) {
            $actions[] = 'renew_delegated_consent';
        }
        if (!$delegatedGrant || !$serviceGrant) {
            $actions[] = 'verify_selected_site_grants';
        }
        if (!$activeSite) {
            $actions[] = 'validate_site_drive_root';
        }

        return [
            'status' => $connection->isActive() && $actions === [] ? 'healthy' : 'action_required',
            'connection' => $connection->getState()->value,
            'sso' => $activeIdentity ? 'verified' : 'missing',
            'delegated_credential' => $usableCredential ? 'usable' : 'reauth_required',
            'delegated_site_grant' => $delegatedGrant ? 'write_verified' : 'missing',
            'service_site_grant' => $serviceGrant ? 'read_verified' : 'missing',
            'site' => $activeSite ? 'active' : 'unavailable',
            'actions_required' => $actions,
            'correlation_ref' => substr(hash('sha256', (string) $connection->getId() . '|' . $connection->getConfigurationVersion()), 0, 16),
        ];
    }
}
