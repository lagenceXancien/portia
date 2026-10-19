<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

use Psr\Log\LoggerInterface;
use Rag\Domain\Repositories\RagWorkspaceConnectionRepositoryInterface;
use Rag\Domain\ValueObjects\RagCircuitState;
use Rag\Domain\ValueObjects\RagConnectionStatus;
use Rag\Domain\ValueObjects\RagProvider;
use Shared\Domain\ValueObjects\Id;

final readonly class PersistentPineconeCircuitBreaker implements PineconeCircuitBreakerInterface
{
    public function __construct(
        private RagWorkspaceConnectionRepositoryInterface $connections,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function assertClosed(Id $workspaceId): void
    {
        $connection = $this->connections->findForWorkspace($workspaceId, RagProvider::PINECONE);
        if ($connection === null || !$connection->isEnabled()) {
            throw new PineconeClientException('PINECONE_DISABLED');
        }
        if ($connection->getCircuitState() === RagCircuitState::OPEN) {
            $openedAt = $connection->getCircuitOpenedAt();
            if ($openedAt === null || $openedAt > new \DateTimeImmutable('-60 seconds')) {
                throw new PineconeClientException('PINECONE_CIRCUIT_OPEN');
            }
            // A temporary outage must not latch the workspace off forever.
            // The reconciliation worker can now probe its pending operation;
            // success closes the circuit, failure immediately opens it again.
            $connection->halfOpenCircuit();
        }
    }

    public function recordSuccess(Id $workspaceId): void
    {
        $connection = $this->connections->findForWorkspace($workspaceId, RagProvider::PINECONE);
        if ($connection === null) {
            return;
        }
        $wasDegraded = $connection->getStatus() === RagConnectionStatus::DEGRADED;
        $connection->markReady();
        if ($wasDegraded) {
            $this->logger?->info('managed_rag_connection_recovered', ['workspace_id' => (string) $workspaceId]);
        }
    }

    public function recordFailure(Id $workspaceId, string $safeCode): void
    {
        $connection = $this->connections->findForWorkspace($workspaceId, RagProvider::PINECONE);
        if ($connection === null) {
            return;
        }
        $wasDegraded = $connection->getStatus() === RagConnectionStatus::DEGRADED;
        $connection->recordFailure($safeCode);
        if (!$wasDegraded) {
            // AX BRAIN is now off for the whole workspace: say so once, loudly.
            $this->logger?->error('managed_rag_connection_degraded', [
                'workspace_id' => (string) $workspaceId,
                'code' => $safeCode,
            ]);
        }
    }
}
