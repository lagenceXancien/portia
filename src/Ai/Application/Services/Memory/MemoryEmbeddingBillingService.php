<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Billing\Domain\Services\CreditReservationHandle;
use Billing\Domain\ValueObjects\CreditCount;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Public facade for reserved automatic memory embeddings.
 */
final class MemoryEmbeddingBillingService
{
    private MemoryEmbeddingBillingContext $context;
    private MemoryIndexBillingExecutor $indexes;
    private MemorySemanticBillingExecutor $semantic;

    public function __construct(
        MemoryEmbeddingBillingContext $context,
    ) {
        $this->context = $context;
        $codec = new MemoryEmbeddingResultCodec();
        $this->indexes = new MemoryIndexBillingExecutor(
            $this->context,
            $codec,
        );
        $this->semantic = new MemorySemanticBillingExecutor(
            $this->context,
            $codec,
        );
    }

    /**
     * @param list<MemoryEntity> $memories
     */
    public function plan(
        WorkspaceEntity $workspace,
        array $memories,
        ?string $semanticQuery,
    ): MemoryEmbeddingPlan {
        return $this->context->plan(
            $workspace,
            $memories,
            $semanticQuery,
        );
    }

    public function indexMemory(
        MemoryEntity $memory,
        MemoryIndexService $index,
    ): CreditCount {
        return $this->indexes->execute(
            $memory,
            $index,
            null,
        );
    }

    public function indexReservedMemory(
        MemoryEntity $memory,
        MemoryIndexService $index,
        CreditReservationHandle $reservation,
    ): CreditCount {
        return $this->indexes->execute(
            $memory,
            $index,
            $reservation,
        );
    }

    /**
     * @param list<MemoryEntity> $memories
     * @return array{scores:array<string,float>,cost:CreditCount}
     */
    public function semanticScores(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $query,
        array $memories,
        MemorySemanticSearchService $semantic,
        MemoryEmbeddingPlan $plan,
    ): array {
        return $this->semantic->execute(
            $workspace,
            $user,
            $query,
            $memories,
            $semantic,
            $plan,
        );
    }
}
