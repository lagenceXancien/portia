<?php

declare(strict_types=1);

namespace Microsoft\Application\Governance;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\Security\TokenVaultInterface;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
use Microsoft\Application\Write\SharePointWriteAdapterInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

final class MicrosoftTenantRetirementService
{
    public function __construct(
        private DelegatedCredentialRepositoryInterface $credentials,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private MicrosoftSelectedGrantRepositoryInterface $grants,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointBindingRepositoryInterface $bindings,
        private TokenVaultInterface $vault,
        private SharePointImportJobRepositoryInterface $imports,
        private SharePointWriteOperationRepositoryInterface $writes,
        private SharePointWriteAdapterInterface $writeAdapter,
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    /**
     * Revokes local access and destroys delegated token material. Imported copies are retained
     * until the externally approved retention policy says otherwise; SharePoint content is never deleted.
     * @return array<string,int|string>
     */
    public function retire(UserEntity $actor, MicrosoftTenantConnectionEntity $connection): array
    {
        $workspaceId = $connection->getWorkspace()->getId();
        $counts = ['credentials' => 0, 'identities' => 0, 'grants' => 0, 'sites' => 0, 'bindings' => 0];
        $this->em->wrapInTransaction(function () use ($connection, $workspaceId, &$counts): void {
            foreach ($this->credentials->listForWorkspaceConnection($workspaceId, $connection->getId()) as $credential) {
                $this->vault->revoke($workspaceId, $credential);
                $counts['credentials']++;
            }
            foreach ($this->identities->listForWorkspaceConnection($workspaceId, $connection->getId()) as $identity) {
                $identity->revoke();
                $counts['identities']++;
            }
            foreach ($this->grants->listForWorkspaceConnection($workspaceId, $connection->getId()) as $grant) {
                $grant->revoke();
                $counts['grants']++;
            }
            foreach ($this->sites->listForWorkspaceConnection($workspaceId, $connection) as $site) {
                foreach ($this->imports->listActiveForWorkspaceSite($workspaceId, $site->getId()) as $job) {
                    $job->cancel();
                }
                foreach ($this->writes->listActiveForWorkspaceSite($workspaceId, $site->getId()) as $operation) {
                    $operation->cancel();
                    $this->writeAdapter->cancel($operation);
                }
                foreach ($this->bindings->listForWorkspaceSite($workspaceId, $site->getId()) as $binding) {
                    $binding->revoke();
                    $counts['bindings']++;
                }
                $site->revoke();
                $counts['sites']++;
            }
            $connection->revoke();
            $this->em->flush();
        });
        $this->audit?->recordBestEffort('microsoft.tenant_retired', 'success', 'user', (string) $actor->getId(), 'microsoft_connection', substr(hash('sha256', (string) $connection->getId()), 0, 16), (string) $workspaceId, ['counts' => $counts, 'imports' => 'retained_pending_policy']);
        return $counts + ['imports' => 'retained_pending_policy'];
    }
}
