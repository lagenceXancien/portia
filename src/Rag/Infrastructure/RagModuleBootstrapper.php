<?php

declare(strict_types=1);

namespace Rag\Infrastructure;

use Application;
use Cron\Domain\Events\CronEvent;
use Easy\EventDispatcher\Mapper\ArrayMapper;
use Override;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagDocumentAccessPolicyInterface;
use Rag\Application\Contracts\RagProviderCredentialProviderInterface;
use Rag\Application\Security\AvataworkRagDocumentAccessPolicy;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\Repositories\RagUsageMetricRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\Repositories\SharePointDocumentUserAccessRepositoryInterface;
use Rag\Infrastructure\Pinecone\CryptographicPineconeJitter;
use Rag\Infrastructure\Pinecone\EnvironmentPineconeCredentialProvider;
use Rag\Infrastructure\Pinecone\PersistentPineconeCircuitBreaker;
use Rag\Infrastructure\Pinecone\PineconeCircuitBreakerInterface;
use Rag\Infrastructure\Pinecone\PineconeDelayInterface;
use Rag\Infrastructure\Pinecone\PineconeJitterInterface;
use Rag\Infrastructure\Pinecone\PineconeManagedRagProvider;
use Rag\Infrastructure\Pinecone\PineconeTransportInterface;
use Rag\Infrastructure\Pinecone\SymfonyPineconeTransport;
use Rag\Infrastructure\Pinecone\SystemPineconeDelay;
use Rag\Infrastructure\Listeners\ProcessManagedRagOperations;
use Rag\Infrastructure\Listeners\DeleteManagedRagWorkspaceData;
use Rag\Infrastructure\Listeners\WarmSharePointEffectiveAccess;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagAssistantBindingRepository;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagRemoteDocumentRepository;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagRemoteOperationRepository;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagUsageMetricRepository;
use Rag\Infrastructure\Repositories\DoctrineOrm\RagWorkspaceConnectionRepository;
use Rag\Infrastructure\Repositories\DoctrineOrm\SharePointDocumentUserAccessRepository;
use Shared\Infrastructure\BootstrapperInterface;
use Workspace\Domain\Events\WorkspaceDeletingEvent;

final readonly class RagModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ArrayMapper $events,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        // The knowledge page is an administration console, not a collaborator
        // application. Its route itself is protected by WORKSPACE_MANAGE.
        $this->events->addEventListener(CronEvent::class, ProcessManagedRagOperations::class);
        $this->events->addEventListener(CronEvent::class, WarmSharePointEffectiveAccess::class);
        $this->events->addEventListener(WorkspaceDeletingEvent::class, DeleteManagedRagWorkspaceData::class);
        $this->app->set(\Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface::class, \Rag\Infrastructure\Repositories\DoctrineOrm\RagMaintenanceCursorRepository::class);
        $this->app->set(RagWorkspaceConnectionRepositoryInterface::class, RagWorkspaceConnectionRepository::class);
        $this->app->set(RagAssistantBindingRepositoryInterface::class, RagAssistantBindingRepository::class);
        $this->app->set(RagRemoteDocumentRepositoryInterface::class, RagRemoteDocumentRepository::class);
        $this->app->set(RagRemoteOperationRepositoryInterface::class, RagRemoteOperationRepository::class);
        $this->app->set(RagUsageMetricRepositoryInterface::class, RagUsageMetricRepository::class);
        $this->app->set(SharePointDocumentUserAccessRepositoryInterface::class, SharePointDocumentUserAccessRepository::class);
        $this->app->set(RagDocumentAccessPolicyInterface::class, AvataworkRagDocumentAccessPolicy::class);
        $this->app->set(RagProviderCredentialProviderInterface::class, EnvironmentPineconeCredentialProvider::class);
        $this->app->set(PineconeTransportInterface::class, SymfonyPineconeTransport::class);
        $this->app->set(PineconeDelayInterface::class, SystemPineconeDelay::class);
        $this->app->set(PineconeJitterInterface::class, CryptographicPineconeJitter::class);
        $this->app->set(PineconeCircuitBreakerInterface::class, PersistentPineconeCircuitBreaker::class);
        $this->app->set(ManagedRagProviderInterface::class, PineconeManagedRagProvider::class);
    }
}
