<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Billing\Domain\Services\CreditReservationHandle;
use Billing\Domain\ValueObjects\CreditCount;
use RuntimeException;
use Throwable;

final class MemoryIndexBillingExecutor
{
    public function __construct(
        private MemoryEmbeddingBillingContext $billing,
        private MemoryEmbeddingResultCodec $codec,
    ) {
    }

    public function execute(
        MemoryEntity $memory,
        MemoryIndexService $index,
        ?CreditReservationHandle $reservation = null,
    ): CreditCount {
        $plan = $reservation ?? $this->billing
            ->plan($memory->getWorkspace(), [$memory], null)
            ->forMemory((string) $memory->getId());
        if ($plan === null) {
            throw new RuntimeException(
                'Memory embedding reservation is unavailable.',
            );
        }

        $stored = $this->billing->resultPayload(
            $plan,
            $memory->getWorkspace(),
        );
        if ($stored !== null) {
            $response = $this->codec->decode(
                $stored,
                sprintf(
                    "[[memory_id:%s]]\n%s",
                    (string) $memory->getId(),
                    (string) $memory->getContent()->value,
                ),
            );
            $this->persistReplay($memory, $index, $plan, $response);
            return new CreditCount(0);
        }
        if ($plan->isTerminal()) {
            return new CreditCount(0);
        }
        if (!$this->billing->claim($plan, $memory->getWorkspace())) {
            throw new RuntimeException(
                'Automatic memory embedding is already in progress.',
            );
        }

        return $this->generateAndPersist($memory, $index, $plan);
    }

    private function persistReplay(
        MemoryEntity $memory,
        MemoryIndexService $index,
        CreditReservationHandle $reservation,
        \Ai\Domain\Embedding\EmbeddingResponse $response,
    ): void {
        try {
            $index->vectors()->persist($memory, $response);
        } finally {
            if (!$reservation->isTerminal()) {
                $this->billing->settle(
                    $reservation,
                    $memory->getWorkspace(),
                    $response->cost,
                );
            }
        }
        $this->billing->clear(
            $reservation,
            $memory->getWorkspace(),
        );
    }

    private function generateAndPersist(
        MemoryEntity $memory,
        MemoryIndexService $index,
        CreditReservationHandle $reservation,
    ): CreditCount {
        try {
            $response = $index->vectors()->generate($memory);
        } catch (Throwable $error) {
            $this->billing->release(
                $reservation,
                $memory->getWorkspace(),
            );
            throw $error;
        }

        try {
            $this->billing->storePayload(
                $reservation,
                $memory->getWorkspace(),
                $this->codec->encode($response),
            );
        } catch (Throwable $error) {
            $this->billing->settle(
                $reservation,
                $memory->getWorkspace(),
                $response->cost,
            );
            throw $error;
        }
        try {
            $index->vectors()->persist($memory, $response);
        } finally {
            $this->billing->settle(
                $reservation,
                $memory->getWorkspace(),
                $response->cost,
            );
        }
        $this->billing->clear(
            $reservation,
            $memory->getWorkspace(),
        );

        return new CreditCount(0);
    }
}
