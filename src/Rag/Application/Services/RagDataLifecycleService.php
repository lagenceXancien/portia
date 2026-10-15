<?php

declare(strict_types=1);

namespace Rag\Application\Services;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagProvider;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class RagDataLifecycleService
{
    private const MAX_WORKSPACES = 200;

    public function __construct(
        private ManagedRagProviderInterface $provider,
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private RagAssistantBindingRepositoryInterface $assistants,
        private MicrosoftTenantConnectionRepositoryInterface $tenantConnections,
        private EntityManagerInterface $em,
    ) {
    }

    public function revokeWorkspace(WorkspaceEntity $workspace): void
    {
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if ($connection === null) {
            return;
        }
        $connection->revoke();
        $this->em->flush();
    }

    public function deleteWorkspaceData(WorkspaceEntity $workspace): void
    {
        $connection = $this->connections->findForWorkspace($workspace->getId(), RagProvider::PINECONE);
        if ($connection === null) {
            return;
        }
        $assistant = $this->assistants->findForWorkspace($workspace->getId());
        if ($assistant === null) {
            $connection->revoke();
            $this->em->flush();

            return;
        }

        // The in-memory enablement lets the destructive server-side call pass the
        // circuit guard without making retrieval visible to concurrent transactions.
        if (!$connection->isEnabled()) {
            $connection->configure(true, $connection->getFeatureFlags());
        }
        $assistant->markDeleting();
        try {
            $this->provider->deleteAssistant($workspace->getId(), $this->reference($assistant));
        } finally {
            // Fail closed even when Pinecone returns an ambiguous outcome. A retry
            // can safely repeat DELETE; local retrieval must remain impossible.
            $connection->revoke();
            $this->em->flush();
        }
    }

    public function deleteEnterpriseData(string $tenantId): int
    {
        $tenantId = (new MicrosoftTenantId($tenantId))->value;
        $connections = $this->connections->listAll(self::MAX_WORKSPACES + 1);
        if (count($connections) > self::MAX_WORKSPACES) {
            // The current enterprise path cannot prove exhaustive coverage of a
            // larger installation. Refuse before any irreversible remote call.
            throw new \RuntimeException('PINECONE_ENTERPRISE_PURGE_CAPACITY_EXCEEDED');
        }
        $deleted = 0;
        foreach ($connections as $connection) {
            if (!$this->belongsToTenant($connection, $tenantId)) {
                continue;
            }
            $this->deleteWorkspaceData($connection->getWorkspace());
            $deleted++;
        }

        return $deleted;
    }

    private function belongsToTenant(RagWorkspaceConnectionEntity $connection, string $tenantId): bool
    {
        foreach ($this->tenantConnections->listForWorkspace($connection->getWorkspace()->getId()) as $tenant) {
            if (hash_equals($tenant->getTenantId()->value, $tenantId)) {
                return true;
            }
        }

        return false;
    }

    private function reference(RagAssistantBindingEntity $assistant): RagAssistantReference
    {
        return new RagAssistantReference(
            'pinecone',
            $assistant->getAssistantName(),
            $assistant->getDataHost(),
            $assistant->getRegion(),
            $assistant->getStatus()->value,
        );
    }
}
