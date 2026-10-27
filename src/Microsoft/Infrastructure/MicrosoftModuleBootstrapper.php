<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure;

use Application;
use Access\Domain\Services\FolderVisibilityGateInterface;
use Cron\Domain\Events\CronEvent;
use Microsoft\Application\Governance\SharePointFolderGate;
use Easy\Container\Attributes\Inject;
use Easy\EventDispatcher\Mapper\ArrayMapper;
use Microsoft\Application\Import\SharePointContentReaderInterface;
use Microsoft\Application\Import\SharePointMalwareScannerInterface;
use Microsoft\Application\Security\MicrosoftClientCredentialProviderInterface;
use Microsoft\Application\Security\MicrosoftApplicationRegistrationPolicy;
use Microsoft\Application\Security\MicrosoftOidcMetadataProviderInterface;
use Microsoft\Domain\Repositories\MicrosoftGroupRoleBindingRepositoryInterface;
use Microsoft\Domain\Repositories\EnterpriseOnboardingRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftCapabilityControlRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftSelectedGrantRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTokenSecretRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDocumentProvenanceRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointImportJobRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointWriteConfirmationRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointWriteOperationRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Microsoft\Application\Write\SharePointWriteAdapterInterface;
use Microsoft\Application\Write\SharePointUploadSessionVaultInterface;
use Microsoft\Application\Security\MasterKeyProviderInterface;
use Microsoft\Application\Security\TokenVaultInterface;
use Microsoft\Application\Graph\ConnectionGraphCapabilityGate;
use Microsoft\Application\Graph\GraphAccessTokenProviderInterface;
use Microsoft\Application\Graph\GraphCapabilityGateInterface;
use Microsoft\Application\Graph\GraphCircuitBreakerInterface;
use Microsoft\Application\Graph\GraphClientAssertionProviderInterface;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\MicrosoftTokenEndpointInterface;
use Microsoft\Infrastructure\Graph\CryptographicGraphJitter;
use Microsoft\Infrastructure\Graph\EnvironmentGraphClientAssertionProvider;
use Microsoft\Infrastructure\Graph\GraphDelayInterface;
use Microsoft\Infrastructure\Graph\GraphJitterInterface;
use Microsoft\Infrastructure\Graph\GraphTransportInterface;
use Microsoft\Infrastructure\Graph\HybridGraphAccessTokenProvider;
use Microsoft\Infrastructure\Graph\InMemoryGraphCircuitBreaker;
use Microsoft\Infrastructure\Graph\MicrosoftTokenEndpoint;
use Microsoft\Infrastructure\Graph\ResilientGraphClient;
use Microsoft\Infrastructure\Graph\SymfonyGraphTransport;
use Microsoft\Infrastructure\Graph\SystemGraphDelay;
use Microsoft\Infrastructure\Import\CommandMalwareScanner;
use Microsoft\Infrastructure\Import\GraphSharePointContentReader;
use Microsoft\Infrastructure\Listeners\ProcessSharePointImports;
use Microsoft\Infrastructure\Listeners\SynchronizeSharePointSources;
use Microsoft\Infrastructure\Listeners\FollowSharePointChanges;
use Microsoft\Infrastructure\Listeners\WarmSharePointFolderAccess;
use Microsoft\Infrastructure\Listeners\RemoveMicrosoftDepartures;
use Microsoft\Infrastructure\Temporal\SharePointImportActivity;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\DelegatedCredentialRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\MicrosoftCapabilityControlRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\MicrosoftSelectedGrantRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\MicrosoftTokenSecretRepository;
use Microsoft\Infrastructure\Security\EnvelopeTokenVault;
use Microsoft\Infrastructure\Security\EnvironmentMasterKeyProvider;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointSiteResolverInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointBindingRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointDriveSelectionRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointSiteConnectionRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointDocumentProvenanceRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointImportJobRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointWriteConfirmationRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointWriteOperationRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\SharePointSourceScopeRepository;
use Microsoft\Infrastructure\Write\GraphSharePointWriteAdapter;
use Microsoft\Infrastructure\Write\EnvelopeSharePointUploadSessionVault;
use Microsoft\Infrastructure\SharePoint\GraphSharePointBrowser;
use Microsoft\Infrastructure\SharePoint\GraphSharePointSiteResolver;
use Microsoft\Infrastructure\Identity\EnvironmentMicrosoftClientCredentialProvider;
use Microsoft\Infrastructure\Identity\MicrosoftOidcMetadataClient;
use Microsoft\Infrastructure\Identity\MicrosoftSsoIdentityProvider;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\MicrosoftGroupRoleBindingRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\EnterpriseOnboardingRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\MicrosoftTenantConnectionRepository;
use Microsoft\Infrastructure\Repositories\DoctrineOrm\MicrosoftWorkspaceIdentityRepository;
use Override;
use Shared\Infrastructure\BootstrapperInterface;
use User\Infrastructure\SSO\IdentityProviderFactory;
use Psr\Container\ContainerInterface;

final class MicrosoftModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private IdentityProviderFactory $identityProviders,
        private ContainerInterface $container,
        private ArrayMapper $events,
        #[Inject('option.microsoft.sso.is_enabled')]
        private bool $ssoEnabled = false,
        #[Inject('option.microsoft.graph.is_enabled')]
        private bool $graphEnabled = false,
        #[Inject('option.microsoft.sso.client_id')]
        private ?string $ssoClientId = null,
        #[Inject('option.microsoft.graph.delegated.client_id')]
        private ?string $delegatedClientId = null,
        #[Inject('option.microsoft.graph.service.client_id')]
        private ?string $serviceClientId = null,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        // Microsoft 365 is configured inside the existing Workspace/Sources
        // journeys. It is not a separate collaborator application.
        if ($this->graphEnabled) {
            (new MicrosoftApplicationRegistrationPolicy())->validate(
                $this->ssoClientId ?? '',
                $this->delegatedClientId ?? '',
                $this->serviceClientId ?? '',
            );
        }
        $this->app->set(
            MicrosoftTenantConnectionRepositoryInterface::class,
            MicrosoftTenantConnectionRepository::class,
        );
        $this->app->set(
            MicrosoftWorkspaceIdentityRepositoryInterface::class,
            MicrosoftWorkspaceIdentityRepository::class,
        );
        $this->app->set(
            MicrosoftGroupRoleBindingRepositoryInterface::class,
            MicrosoftGroupRoleBindingRepository::class,
        );
        $this->app->set(
            EnterpriseOnboardingRepositoryInterface::class,
            EnterpriseOnboardingRepository::class,
        );
        $this->app->set(
            MicrosoftOidcMetadataProviderInterface::class,
            MicrosoftOidcMetadataClient::class,
        );
        $this->app->set(
            MicrosoftClientCredentialProviderInterface::class,
            EnvironmentMicrosoftClientCredentialProvider::class,
        );
        $this->app->set(DelegatedCredentialRepositoryInterface::class, DelegatedCredentialRepository::class);
        $this->app->set(
            MicrosoftCapabilityControlRepositoryInterface::class,
            MicrosoftCapabilityControlRepository::class,
        );
        $this->app->set(MicrosoftSelectedGrantRepositoryInterface::class, MicrosoftSelectedGrantRepository::class);
        $this->app->set(MicrosoftTokenSecretRepositoryInterface::class, MicrosoftTokenSecretRepository::class);
        $this->app->set(MasterKeyProviderInterface::class, EnvironmentMasterKeyProvider::class);
        $this->app->set(TokenVaultInterface::class, EnvelopeTokenVault::class);
        $this->app->set(GraphTransportInterface::class, SymfonyGraphTransport::class);
        $this->app->set(GraphDelayInterface::class, SystemGraphDelay::class);
        $this->app->set(GraphJitterInterface::class, CryptographicGraphJitter::class);
        $this->app->set(GraphCircuitBreakerInterface::class, InMemoryGraphCircuitBreaker::class);
        $this->app->set(MicrosoftTokenEndpointInterface::class, MicrosoftTokenEndpoint::class);
        $this->app->set(
            GraphClientAssertionProviderInterface::class,
            EnvironmentGraphClientAssertionProvider::class,
        );
        $this->app->set(GraphAccessTokenProviderInterface::class, HybridGraphAccessTokenProvider::class);
        $this->app->set(
            GraphCapabilityGateInterface::class,
            new ConnectionGraphCapabilityGate(
                $this->container->get(MicrosoftTenantConnectionRepositoryInterface::class),
                $this->container->get(MicrosoftCapabilityControlRepositoryInterface::class),
                $this->graphEnabled,
            ),
        );
        $this->app->set(GraphClientInterface::class, ResilientGraphClient::class);
        $this->app->set(SharePointSiteConnectionRepositoryInterface::class, SharePointSiteConnectionRepository::class);
        $this->app->set(SharePointDriveSelectionRepositoryInterface::class, SharePointDriveSelectionRepository::class);
        $this->app->set(SharePointBindingRepositoryInterface::class, SharePointBindingRepository::class);
        $this->app->set(SharePointSourceScopeRepositoryInterface::class, SharePointSourceScopeRepository::class);
        $this->app->set(SharePointSiteResolverInterface::class, GraphSharePointSiteResolver::class);
        $this->app->set(SharePointBrowserInterface::class, GraphSharePointBrowser::class);
        $this->app->set(
            SharePointImportJobRepositoryInterface::class,
            SharePointImportJobRepository::class,
        );
        $this->app->set(SharePointImportActivity::class, SharePointImportActivity::class);
        $this->app->set(
            SharePointDocumentProvenanceRepositoryInterface::class,
            SharePointDocumentProvenanceRepository::class,
        );
        $this->app->set(SharePointContentReaderInterface::class, GraphSharePointContentReader::class);
        $this->app->set(SharePointMalwareScannerInterface::class, CommandMalwareScanner::class);
        // SharePoint's rights decide who sees a bound folder (AX Brain and SharePoint, lot 4).
        $this->app->set(FolderVisibilityGateInterface::class, SharePointFolderGate::class);
        $this->app->set(SharePointWriteConfirmationRepositoryInterface::class, SharePointWriteConfirmationRepository::class);
        $this->app->set(SharePointWriteOperationRepositoryInterface::class, SharePointWriteOperationRepository::class);
        $this->app->set(SharePointUploadSessionVaultInterface::class, EnvelopeSharePointUploadSessionVault::class);
        $this->app->set(SharePointWriteAdapterInterface::class, GraphSharePointWriteAdapter::class);
        $this->events->addEventListener(CronEvent::class, ProcessSharePointImports::class);
        $this->events->addEventListener(CronEvent::class, SynchronizeSharePointSources::class);
        $this->events->addEventListener(CronEvent::class, FollowSharePointChanges::class);
        $this->events->addEventListener(CronEvent::class, WarmSharePointFolderAccess::class);
        $this->events->addEventListener(CronEvent::class, RemoveMicrosoftDepartures::class);

        if ($this->ssoEnabled) {
            $this->identityProviders->register('microsoft', MicrosoftSsoIdentityProvider::class);
        }
    }
}
