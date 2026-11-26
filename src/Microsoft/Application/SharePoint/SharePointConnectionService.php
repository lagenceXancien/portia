<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
use Microsoft\Application\Write\SharePointWriteAdapterInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Domain\ValueObjects\SelectedGrantState;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class SharePointConnectionService
{
    public function __construct(
        private SharePointSiteResolverInterface $resolver,
        private SharePointBrowserInterface $browser,
        private MicrosoftSelectedGrantRepositoryInterface $grants,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointDriveSelectionRepositoryInterface $drives,
        private SharePointBindingRepositoryInterface $bindings,
        private SharePointUrlPolicy $urls,
        private SharePointImportJobRepositoryInterface $imports,
        private SharePointWriteOperationRepositoryInterface $writes,
        private SharePointWriteAdapterInterface $writeAdapter,
        private EntityManagerInterface $em,
        private ?SecurityAuditTrail $audit = null,
        private ?\Microsoft\Application\Graph\SelectedPermissionProbe $probe = null,
    ) {
    }
    public function connectSite(UserEntity $operator, MicrosoftTenantConnectionEntity $connection, GraphSecurityContext $delegatedContext, string $urlOrId): SharePointSiteConnectionEntity
    {
        if (!$connection->isActive() || !$connection->getWorkspace()->getId()->equals($delegatedContext->workspaceId) || $delegatedContext->mode !== GraphAccessMode::DELEGATED) {
            throw new DomainException('SharePoint site connection is unavailable.');
        }
        try {
            $candidate = str_starts_with(trim($urlOrId), 'https://') ? $this->resolver->byUrl($delegatedContext, $urlOrId) : $this->resolver->byId($delegatedContext, $urlOrId);
        } catch (\Microsoft\Application\Graph\GraphClientException $error) {
            // Under Sites.Selected, Microsoft answers 403 for a site the
            // Delegated application was not given.
            if ($error->httpStatus === 403) {
                throw new SharePointAuthorizationRequiredException(['delegated', 'service']);
            }
            throw $error;
        }
        $missing = $this->ensureReadGrants($connection, $delegatedContext, $candidate->siteId);
        if ($missing !== []) {
            $this->em->flush();
            throw new SharePointAuthorizationRequiredException($missing, $candidate->siteId);
        }
        $site = $this->sites->findForWorkspaceConnectionAndSite($delegatedContext->workspaceId, $connection, $candidate->siteId);
        if ($site === null) {
            $site = new SharePointSiteConnectionEntity($connection->getWorkspace(), $connection, $candidate->siteId, $candidate->webUrl, $this->urls);
            $this->sites->add($site);
        }
        $site->verify($this->delegatedRole($connection, $candidate->siteId), SelectedGrantRole::READ);
        $this->em->flush();
        $this->audit('microsoft.sharepoint.site_connected', $operator, $site->getId()->__toString(), $connection->getWorkspace()->getId()->__toString());
        return $site;
    }
    public function selectDrive(UserEntity $operator, GraphSecurityContext $context, SharePointSiteConnectionEntity $site, string $driveId, ?string $rootId = null): SharePointDriveSelectionEntity
    {
        if (!$site->getWorkspace()->getId()->equals($context->workspaceId) || !$site->isActive()) {
            throw new DomainException('SharePoint site is unavailable.');
        }
        $candidate = null;
        foreach ($this->browser->drives($context, $site->getSiteId()) as $drive) {
            if (hash_equals($drive->id, $driveId)) {
                    $candidate = $drive;
                    break;
            }
        }
        if ($candidate === null) {
            throw new DomainException('SharePoint drive does not belong to the selected site.');
        }
        // Several libraries per site (lot 2): following one twice changes nothing.
        $known = $this->drives->findForWorkspaceSiteAndDrive($context->workspaceId, $site, $candidate->id);
        if ($known !== null) {
            return $known;
        }
        $unboundedDrive = new SharePointDriveSelectionEntity($site, $candidate->id, $candidate->displayName, $candidate->webUrl, $this->urls);
        $root = $rootId === null
            ? $this->browser->root($context, $unboundedDrive)
            : $this->browser->item($context, $unboundedDrive, $rootId);
        if (!$root->folder) {
            throw new DomainException('SharePoint root item must be a folder.');
        }
        $rootId = $root->id;
        $etag = $root->etag;
        $selection = new SharePointDriveSelectionEntity($site, $candidate->id, $candidate->displayName, $candidate->webUrl, $this->urls, $rootId, $etag);
        $this->drives->add($selection);
        $this->em->flush();
        $this->audit('microsoft.sharepoint.drive_selected', $operator, (string)$selection->getId(), (string)$site->getWorkspace()->getId());
        return $selection;
    }

    /**
     * Stops following a library (lot 2). A library some folder is bound to
     * stays: removing it would take the folder's documents with it.
     *
     * @throws SharePointLibraryInUseException
     */
    public function unselectDrive(UserEntity $operator, SharePointDriveSelectionEntity $drive): void
    {
        $site = $drive->getSite();
        foreach ($this->bindings->listForWorkspaceSite($site->getWorkspace()->getId(), $site->getId()) as $binding) {
            if ($binding->getDrive()->getId()->equals($drive->getId())) {
                throw new SharePointLibraryInUseException($drive);
            }
        }
        $this->drives->remove($drive);
        $this->em->flush();
        $this->audit(
            'microsoft.sharepoint.drive_unselected',
            $operator,
            (string) $drive->getId(),
            (string) $site->getWorkspace()->getId(),
        );
    }
    public function bind(
        UserEntity $operator,
        WorkFolderEntity $folder,
        SharePointDriveSelectionEntity $drive,
        GraphSecurityContext $context,
        string $folderItemId,
        string $displayPath,
        bool $includeSubfolders = true,
    ): SharePointBindingEntity {
        $existing = $this->bindings->findForWorkspaceWorkFolder($folder->getWorkspace()->getId(), $folder);
        if ($existing !== null && $existing->includesSubfolders() !== $includeSubfolders) {
            throw new SharePointWorkFolderAlreadyBoundException();
        }
        if ($existing === null) {
            $this->assertNoNestedImport($folder, $drive, $includeSubfolders);
        }
        if ($existing !== null) {
            $requestedRootId = $folderItemId !== '' ? $folderItemId : $drive->getRootItemId();
            $sameRoot = $requestedRootId !== null
                ? hash_equals($existing->getFolderItemId(), $requestedRootId)
                : $displayPath === '/' && $existing->getDisplayPath() === '/';
            if (
                $existing->getDrive()->getId()->equals($drive->getId())
                && $sameRoot
                && $existing->getState()->value === 'active'
            ) {
                return $existing;
            }

            throw new SharePointWorkFolderAlreadyBoundException();
        }
        if ($folderItemId === '') {
            $root = $this->browser->root($context, $drive);
            $folderItemId = $root->id;
            $displayPath = '/';
        }
        $item = $this->browser->item($context, $drive, $folderItemId);
        if (!$item->folder) {
            throw new DomainException('Only a SharePoint folder can be bound.');
        }
        $binding = new SharePointBindingEntity(
            $folder,
            $drive->getSite(),
            $drive,
            $folderItemId,
            $displayPath,
            $item->etag,
            $item->ctag,
            $includeSubfolders,
        );
        $this->bindings->add($binding);
        $this->em->flush();
        $this->audit('microsoft.sharepoint.binding_created', $operator, (string)$binding->getId(), (string)$folder->getWorkspace()->getId());
        return $binding;
    }
    /**
     * A folder whose binding takes its subfolders imports everything below
     * it, so a binding above or below it on the same site would import the
     * same files twice. Bindings that leave out subfolders nest freely.
     */
    private function assertNoNestedImport(
        WorkFolderEntity $folder,
        SharePointDriveSelectionEntity $drive,
        bool $includeSubfolders,
    ): void {
        $siteBindings = $this->bindings->listForWorkspaceSite(
            $folder->getWorkspace()->getId(),
            $drive->getSite()->getId(),
        );
        foreach ($siteBindings as $other) {
            if ($other->getState()->value !== 'active') {
                continue;
            }
            if (!$includeSubfolders && !$other->includesSubfolders()) {
                continue;
            }
            $otherFolder = $other->getWorkFolder();
            if (
                in_array($otherFolder, $folder->getAncestors(), true)
                || in_array($folder, $otherFolder->getAncestors(), true)
            ) {
                throw new SharePointWorkFolderAlreadyBoundException();
            }
        }
    }
    public function disconnectSite(UserEntity $operator, SharePointSiteConnectionEntity $site): void
    {
        $this->cancelActiveOperations($site);
        $site->revoke();
        foreach ($this->bindings->listForWorkspaceSite($site->getWorkspace()->getId(), $site->getId()) as $binding) {
            $binding->revoke();
        } $this->em->flush();
        $this->audit('microsoft.sharepoint.site_disconnected', $operator, (string)$site->getId(), (string)$site->getWorkspace()->getId());
    }

    public function suspendSite(UserEntity $operator, SharePointSiteConnectionEntity $site): void
    {
        $this->cancelActiveOperations($site);
        $site->suspend();
        foreach ($this->bindings->listForWorkspaceSite($site->getWorkspace()->getId(), $site->getId()) as $binding) {
            if ($binding->getState()->value === 'active') {
                $binding->markStale();
            }
        }
        $this->em->flush();
        $this->audit(
            'microsoft.sharepoint.site_suspended',
            $operator,
            (string) $site->getId(),
            (string) $site->getWorkspace()->getId(),
        );
    }

    public function revalidateSite(
        UserEntity $operator,
        SharePointSiteConnectionEntity $site,
    ): SharePointSiteConnectionEntity {
        $workspaceId = $site->getWorkspace()->getId();
        $connection = $site->getConnection();
        $delegated = $this->grants->findForWorkspaceConnectionSiteAndMode(
            $workspaceId,
            $connection,
            $site->getSiteId(),
            GraphAccessMode::DELEGATED,
        );
        $service = $this->grants->findForWorkspaceConnectionSiteAndMode(
            $workspaceId,
            $connection,
            $site->getSiteId(),
            GraphAccessMode::SERVICE,
        );
        // Knowledge needs read access only: a delegated write grant still
        // pending must not take a readable site (and all its sources) offline.
        if (!self::readable($delegated) || $service?->getState() !== SelectedGrantState::VERIFIED) {
            $site->markStale('selected_grant_unverified');
            $this->em->flush();
            throw new SharePointAuthorizationRequiredException(
                array_values(array_filter([
                    self::readable($delegated) ? null : 'delegated',
                    $service?->getState() === SelectedGrantState::VERIFIED ? null : 'service',
                ])),
                $site->getSiteId(),
            );
        }
        $site->verify($this->delegatedRole($connection, $site->getSiteId()), SelectedGrantRole::READ);
        $this->em->flush();
        $this->audit(
            'microsoft.sharepoint.site_revalidated',
            $operator,
            (string) $site->getId(),
            (string) $workspaceId,
        );

        return $site;
    }

    public function revalidateBinding(
        UserEntity $operator,
        SharePointBindingEntity $binding,
        GraphSecurityContext $context,
    ): SharePointBindingEntity {
        if (!$binding->getWorkspace()->getId()->equals($context->workspaceId)) {
            throw new DomainException('SharePoint binding is unavailable.');
        }
        $item = $this->browser->itemWithinRoot(
            $context,
            $binding->getDrive(),
            $binding->getFolderItemId(),
            $binding->getFolderItemId(),
        );
        if (!$item->folder) {
            $binding->markStale();
            $this->em->flush();
            throw new DomainException('The bound SharePoint item is no longer a folder.');
        }
        $binding->recordRevalidation($item->etag, $item->ctag);
        $this->em->flush();
        $this->audit(
            'microsoft.sharepoint.binding_revalidated',
            $operator,
            (string) $binding->getId(),
            (string) $binding->getWorkspace()->getId(),
        );

        return $binding;
    }

    public function unbind(UserEntity $operator, SharePointBindingEntity $binding): void
    {
        $binding->revoke();
        $this->em->flush();
        $this->audit(
            'microsoft.sharepoint.binding_revoked',
            $operator,
            (string) $binding->getId(),
            (string) $binding->getWorkspace()->getId(),
        );
    }
    /**
     * Declares and checks the two read grants a site needs, so that pasting a
     * site address is enough once Microsoft's administrator has granted them.
     * Until 02/10 they could only be declared and tested through the API: a
     * new client could not add a site from the interface at all.
     *
     * @return list<'delegated'|'service'> applications still without read access
     */
    private function ensureReadGrants(
        MicrosoftTenantConnectionEntity $connection,
        GraphSecurityContext $delegatedContext,
        string $siteId,
    ): array {
        $missing = [];
        // The site was just resolved with the member's delegated token: the
        // Delegated application can read it.
        $delegated = $this->grantFor($connection, $siteId, GraphAccessMode::DELEGATED);
        if (!self::readable($delegated)) {
            $delegated->recordProbe(SelectedGrantRole::READ);
        }
        $service = $this->grantFor($connection, $siteId, GraphAccessMode::SERVICE);
        $serviceClientId = $connection->getServiceClientId();
        if ($service->getState() !== SelectedGrantState::VERIFIED && $this->probe !== null && $serviceClientId !== null) {
            $this->probe->probe(new GraphSecurityContext(
                $delegatedContext->workspaceId,
                $connection->getId(),
                $connection->getTenantId(),
                $serviceClientId,
                GraphAccessMode::SERVICE,
                'site_connect',
            ), $service);
        }
        if (!self::readable($delegated)) {
            $missing[] = 'delegated';
        }
        if ($service->getState() !== SelectedGrantState::VERIFIED) {
            $missing[] = 'service';
        }
        $this->em->flush();

        return $missing;
    }

    private function grantFor(
        MicrosoftTenantConnectionEntity $connection,
        string $siteId,
        GraphAccessMode $mode,
    ): \Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity {
        $workspaceId = $connection->getWorkspace()->getId();
        $grant = $this->grants->findForWorkspaceConnectionSiteAndMode($workspaceId, $connection, $siteId, $mode);
        if ($grant === null) {
            $clientId = $mode === GraphAccessMode::DELEGATED ? $connection->getDelegatedClientId() : $connection->getServiceClientId();
            if ($clientId === null) {
                throw new DomainException('Microsoft application configuration is incomplete.');
            }
            $grant = new \Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity(
                $connection->getWorkspace(), $connection, $clientId, $siteId, $mode, SelectedGrantRole::READ,
            );
            $this->grants->add($grant);
        }

        return $grant;
    }

    /** Verified, or a write grant still pending whose read access is proven. */
    private static function readable(?\Microsoft\Domain\Entities\MicrosoftSelectedGrantEntity $grant): bool
    {
        return $grant !== null && (
            $grant->getState() === SelectedGrantState::VERIFIED
            || in_array($grant->getObservedRole(), [SelectedGrantRole::READ, SelectedGrantRole::WRITE], true)
        );
    }

    private function delegatedRole(MicrosoftTenantConnectionEntity $connection, string $siteId): SelectedGrantRole
    {
        $grant = $this->grants->findForWorkspaceConnectionSiteAndMode($connection->getWorkspace()->getId(), $connection, $siteId, GraphAccessMode::DELEGATED);

        return $grant?->getState() === SelectedGrantState::VERIFIED ? $grant->getRequiredRole() : SelectedGrantRole::READ;
    }

    private function audit(string $event, UserEntity $operator, string $subject, string $workspace): void
    {
        $this->audit?->recordBestEffort($event, 'success', 'user', (string)$operator->getId(), 'sharepoint_resource', $subject, $workspace, []);
    }

    private function cancelActiveOperations(SharePointSiteConnectionEntity $site): void
    {
        $workspaceId = $site->getWorkspace()->getId();
        foreach ($this->imports->listActiveForWorkspaceSite($workspaceId, $site->getId()) as $job) {
            $job->cancel();
        }
        foreach ($this->writes->listActiveForWorkspaceSite($workspaceId, $site->getId()) as $operation) {
            $operation->cancel();
            $this->writeAdapter->cancel($operation);
        }
    }
}
