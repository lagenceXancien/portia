<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use RuntimeException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Two-tier memory recall: free verbatim context for small collections and
 * reserved semantic retrieval above the threshold.
 */
class MemoryRetrievalService
{
    public const DEFAULT_VERBATIM_THRESHOLD = 20;

    public function __construct(
        private MemoryIndexService $index,
        private MemoryRankingService $ranking,
        private MemorySemanticSearchService $semantic,
        private ?MemoryEmbeddingBillingService $billing = null,
        #[Inject('option.features.tools.memory.verbatim_threshold')]
        private ?int $verbatimThreshold = null,
    ) {
    }

    public function retrieve(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $query,
        int $topN = 8,
    ): MemoryRetrievalResult {
        $memories = $this->load($user, $workspace);
        $total = count($memories);
        if ($total === 0) {
            return new MemoryRetrievalResult(
                [],
                0,
                MemoryRetrievalResult::VERBATIM,
                new CreditCount(0),
            );
        }

        if ($total <= $this->threshold()) {
            // Deterministic order keeps the cached static prompt byte-identical across turns.
            usort(
                $memories,
                static fn(MemoryEntity $a, MemoryEntity $b): int =>
                    strcmp((string) $a->getId()->getValue(), (string) $b->getId()->getValue())
            );

            return new MemoryRetrievalResult(
                $memories,
                $total,
                MemoryRetrievalResult::VERBATIM,
                new CreditCount(0),
            );
        }

        if ($this->billing === null) {
            return $this->lexicalFallback($memories, $query, $topN);
        }

        try {
            $plan = $this->billing->plan(
                $workspace,
                $memories,
                $this->ranking->deservesEmbedding($query)
                    ? $query
                    : null,
            );
        } catch (Throwable) {
            return $this->lexicalFallback(
                $memories,
                $query,
                $topN,
            );
        }

        return $this->retrieveRanked(
            $user,
            $workspace,
            $query,
            $topN,
            $memories,
            $plan,
        );
    }

    /**
     * Cache-stable static memory index (pinned + preferences + compact counts)
     * injected into the cached system prefix when the collection exceeds the
     * verbatim threshold. Costs zero embeddings.
     */
    public function staticIndex(
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): ?string {
        $memories = $this->load($user, $workspace);
        if (count($memories) <= $this->threshold()) {
            return null;
        }

        return (new MemoryIndexPresenter())->buildStaticIndex($memories);
    }

    /**
     * @param list<MemoryEntity> $memories
     */
    private function retrieveRanked(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $query,
        int $topN,
        array $memories,
        MemoryEmbeddingPlan $plan,
    ): MemoryRetrievalResult {
        $cost = new CreditCount(0);
        try {
            $cost = $this->indexMemories(
                $user,
                $workspace,
                $plan,
            );
            $semantic = $this->semanticResult(
                $user,
                $workspace,
                $query,
                $memories,
                $plan,
            );
            $cost = $this->addCost($cost, $semantic['cost']);
            $selected = $this->ranking->select(
                $memories,
                $query,
                $semantic['scores'],
                $topN,
            );

            return new MemoryRetrievalResult(
                $selected,
                count($memories),
                $semantic['strategy'],
                $cost,
            );
        } catch (Throwable) {
            return $this->lexicalFallback(
                $memories,
                $query,
                $topN,
            );
        }
    }

    /**
     * @param list<MemoryEntity> $memories
     * @return array{
     *   scores:array<string,float>,
     *   cost:CreditCount,
     *   strategy:string
     * }
     */
    private function semanticResult(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $query,
        array $memories,
        MemoryEmbeddingPlan $plan,
    ): array {
        if (!$this->ranking->deservesEmbedding($query)) {
            return [
                'scores' => [],
                'cost' => new CreditCount(0),
                'strategy' => MemoryRetrievalResult::LEXICAL,
            ];
        }
        if ($this->billing === null) {
            return [
                'scores' => [],
                'cost' => new CreditCount(0),
                'strategy' => MemoryRetrievalResult::LEXICAL,
            ];
        }

        try {
            $result = $this->billing->semanticScores(
                $workspace,
                $user,
                $query,
                $memories,
                $this->semantic,
                $plan,
            );

            return [
                ...$result,
                'strategy' => MemoryRetrievalResult::HYBRID,
            ];
        } catch (Throwable) {
            return [
                'scores' => [],
                'cost' => new CreditCount(0),
                'strategy' => MemoryRetrievalResult::LEXICAL,
            ];
        }
    }

    /**
     * @param list<MemoryEntity> $memories
     */
    private function lexicalFallback(
        array $memories,
        string $query,
        int $topN,
    ): MemoryRetrievalResult {
        return new MemoryRetrievalResult(
            $this->ranking->select(
                $memories,
                $query,
                [],
                $topN,
            ),
            count($memories),
            MemoryRetrievalResult::LEXICAL,
            new CreditCount(0),
        );
    }

    private function indexMemories(
        UserEntity $user,
        WorkspaceEntity $workspace,
        MemoryEmbeddingPlan $plan,
    ): CreditCount {
        if ($this->billing === null) {
            return $this->index
                ->ensureIndexed($user, $workspace)
                ->cost;
        }

        return $this->index->ensureIndexedWith(
            $user,
            $workspace,
            function (MemoryEntity $memory) use ($plan): CreditCount {
                $reservation = $plan->forMemory(
                    (string) $memory->getId(),
                );
                if ($reservation === null) {
                    throw new RuntimeException(
                        'Memory embedding reservation is unavailable.',
                    );
                }

                return $this->billing->indexReservedMemory(
                    $memory,
                    $this->index,
                    $reservation,
                );
            },
        )->cost;
    }

    private function threshold(): int
    {
        return max(
            0,
            $this->verbatimThreshold
                ?? self::DEFAULT_VERBATIM_THRESHOLD,
        );
    }

    /**
     * @return list<MemoryEntity>
     */
    private function load(
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): array {
        $memories = [];
        foreach ($this->index->candidates($user, $workspace) as $memory) {
            if ($memory instanceof MemoryEntity && !$memory->isExpired()) {
                $memories[] = $memory;
            }
        }

        return $memories;
    }

    private function addCost(
        CreditCount $left,
        CreditCount $right,
    ): CreditCount {
        return new CreditCount(
            (float) $left->value + (float) $right->value,
        );
    }
}
