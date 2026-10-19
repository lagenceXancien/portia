<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Billing\Domain\Services\CreditReservationHandle;
use Billing\Domain\ValueObjects\CreditCount;
use RuntimeException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class MemorySemanticBillingExecutor
{
    public function __construct(
        private MemoryEmbeddingBillingContext $billing,
        private MemoryEmbeddingResultCodec $codec,
    ) {
    }

    /**
     * @param list<MemoryEntity> $memories
     * @return array{scores:array<string,float>,cost:CreditCount}
     */
    public function execute(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $query,
        array $memories,
        MemorySemanticSearchService $semantic,
        MemoryEmbeddingPlan $plan,
    ): array {
        $reservation = $plan->queryReservation;
        if ($reservation === null) {
            throw new RuntimeException(
                'Semantic memory reservation is unavailable.',
            );
        }

        $stored = $this->billing->resultPayload(
            $reservation,
            $workspace,
        );
        if ($stored !== null) {
            $response = $this->codec->decode($stored);
            if (!$reservation->isTerminal()) {
                $this->billing->settle(
                    $reservation,
                    $workspace,
                    $response->cost,
                );
            }

            return $this->scores(
                $user,
                $memories,
                $semantic,
                $response,
            );
        }

        return $this->scores(
            $user,
            $memories,
            $semantic,
            $this->generate(
                $workspace,
                $query,
                $semantic,
                $reservation,
            ),
        );
    }

    /**
     * @param list<MemoryEntity> $memories
     * @return array{scores:array<string,float>,cost:CreditCount}
     */
    private function scores(
        UserEntity $user,
        array $memories,
        MemorySemanticSearchService $semantic,
        \Ai\Domain\Embedding\EmbeddingResponse $response,
    ): array {
        $result = $semantic->scoresFromResponse(
            $user,
            $response,
            $memories,
        );

        return [
            'scores' => $result['scores'],
            'cost' => new CreditCount(0),
        ];
    }

    private function generate(
        WorkspaceEntity $workspace,
        string $query,
        MemorySemanticSearchService $semantic,
        CreditReservationHandle $reservation,
    ): \Ai\Domain\Embedding\EmbeddingResponse {
        if ($reservation->isTerminal()) {
            throw new RuntimeException(
                'The semantic query result is unavailable.',
            );
        }
        if (!$this->billing->claim($reservation, $workspace)) {
            throw new RuntimeException(
                'Semantic memory retrieval is already in progress.',
            );
        }
        try {
            $response = $semantic->generate($query);
        } catch (Throwable $error) {
            $this->billing->release($reservation, $workspace);
            throw $error;
        }
        try {
            $this->billing->storePayload(
                $reservation,
                $workspace,
                $this->codec->encode($response),
            );
        } catch (Throwable $error) {
            $this->billing->settle(
                $reservation,
                $workspace,
                $response->cost,
            );
            throw $error;
        }
        // Commit provider cost before the fallible vector-store search.
        $this->billing->settle(
            $reservation,
            $workspace,
            $response->cost,
        );

        return $response;
    }
}
