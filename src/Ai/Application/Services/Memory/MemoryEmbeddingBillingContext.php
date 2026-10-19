<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Services\CreditReservationHandle;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Shared zero/paid ledger primitives for memory embedding executors.
 */
final class MemoryEmbeddingBillingContext
{
    public function __construct(
        private CreditReservationService $reservations,
        private CostCalculator $calculator,
        #[Inject('option.billing.charge_for_data_units')]
        mixed $chargeForDataUnits = null,
        #[Inject('option.embeddings.model')]
        private string $embeddingModel = 'text-embedding-3-small',
    ) {
        $this->chargeForDataUnits = $chargeForDataUnits === null
            || (bool) $chargeForDataUnits;
    }

    private bool $chargeForDataUnits;

    /**
     * @param list<MemoryEntity> $memories
     */
    public function plan(
        WorkspaceEntity $workspace,
        array $memories,
        ?string $semanticQuery,
    ): MemoryEmbeddingPlan {
        $memoryReservations = [];
        $queryReservation = null;
        try {
            foreach (
                array_slice(
                    $memories,
                    0,
                    MemoryIndexService::DEFAULT_MAX_EMBEDDINGS,
                ) as $memory
            ) {
                if ($memory->needsIndexing()) {
                    $memoryReservations[(string) $memory->getId()] =
                        $this->reserveMemory($memory);
                }
            }
            if ($semanticQuery !== null) {
                $queryReservation = $this->reserveQuery(
                    $workspace,
                    $semanticQuery,
                    $memories,
                );
            }
        } catch (Throwable $error) {
            $this->releasePlan(
                $workspace,
                $memoryReservations,
                $queryReservation,
            );
            throw $error;
        }

        return new MemoryEmbeddingPlan(
            $memoryReservations,
            $queryReservation,
        );
    }

    public function resultPayload(
        CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): ?array {
        return $this->reservations->providerResult(
            $reservation,
            $workspace,
        );
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function storePayload(
        CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
        array $payload,
    ): void {
        $this->reservations->storeProviderResult(
            $reservation,
            $workspace,
            $payload,
        );
    }

    public function clear(
        CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): void {
        $this->reservations->storeProviderResult(
            $reservation,
            $workspace,
            null,
        );
    }

    public function claim(
        CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): bool {
        return $this->reservations->claimProviderCall(
            $reservation,
            $workspace,
        );
    }

    public function release(
        ?CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
    ): void {
        $this->reservations->release($reservation, $workspace);
    }

    public function settle(
        CreditReservationHandle $reservation,
        WorkspaceEntity $workspace,
        CreditCount $cost,
    ): void {
        $model = $this->model();
        if (!$this->isBillable($workspace, $model)) {
            $cost = new CreditCount(0);
        }
        $this->reservations->settle(
            $reservation,
            $workspace,
            $cost,
            $model,
        );
    }

    /**
     * @param array<string,CreditReservationHandle> $memoryReservations
     */
    private function releasePlan(
        WorkspaceEntity $workspace,
        array $memoryReservations,
        ?CreditReservationHandle $queryReservation,
    ): void {
        foreach ($memoryReservations as $reservation) {
            $this->release($reservation, $workspace);
        }
        $this->release($queryReservation, $workspace);
    }

    private function reserveMemory(
        MemoryEntity $memory,
    ): ?CreditReservationHandle {
        $model = $this->model();
        $content = (string) $memory->getContent()->value;
        $fingerprint = hash(
            'sha256',
            implode(':', [
                $model->value,
                (string) $memory->getId(),
                (string) $memory->getMemoryHash(),
            ]),
        );

        $workspace = $memory->getWorkspace();
        $estimate = $this->estimate(
            $workspace,
            $model,
            mb_strlen($content),
        );
        $correlationId = hash(
            'sha256',
            'memory:' . (string) $memory->getId()
                . ':' . (string) $memory->getMemoryHash(),
        );
        if (!$this->isBillable($workspace, $model)) {
            return $this->reservations->reserveLedgerHandle(
                $workspace,
                $model,
                'automatic_memory_write',
                $correlationId,
                requestFingerprint: $fingerprint,
            );
        }

        return $this->reservations->reserveHandle(
            $workspace,
            $estimate,
            $model,
            'automatic_memory_write',
            $correlationId,
            requestFingerprint: $fingerprint,
        );
    }

    /**
     * @param list<MemoryEntity> $memories
     */
    private function reserveQuery(
        WorkspaceEntity $workspace,
        string $query,
        array $memories,
    ): ?CreditReservationHandle {
        $model = $this->model();
        $parts = [
            'model' => $model->value,
            'query' => $query,
            'memories' => array_map(
                static fn(MemoryEntity $memory): array => [
                    'id' => (string) $memory->getId(),
                    'hash' => $memory->getMemoryHash(),
                ],
                $memories,
            ),
        ];
        $fingerprint = hash(
            'sha256',
            (string) json_encode($parts),
        );
        $cacheWindow = gmdate('Y-m-d-H');

        $estimate = $this->estimate(
            $workspace,
            $model,
            mb_strlen($query),
        );
        $correlationId = hash(
            'sha256',
            $fingerprint . ':' . $cacheWindow,
        );
        if (!$this->isBillable($workspace, $model)) {
            return $this->reservations->reserveLedgerHandle(
                $workspace,
                $model,
                'automatic_memory_query',
                $correlationId,
                requestFingerprint: $fingerprint,
            );
        }

        return $this->reservations->reserveHandle(
            $workspace,
            $estimate,
            $model,
            'automatic_memory_query',
            $correlationId,
            requestFingerprint: $fingerprint,
        );
    }

    private function estimate(
        WorkspaceEntity $workspace,
        Model $model,
        int $characters,
    ): CreditCount {
        $estimate = $this->calculator->calculate(
            max(1, $characters),
            $model,
        );
        if (
            $this->isBillable($workspace, $model)
            && (
                $estimate->value === null
                || !is_finite((float) $estimate->value)
                || (float) $estimate->value <= 0
            )
        ) {
            throw new InsufficientCreditsException();
        }

        return $estimate;
    }

    private function isBillable(
        WorkspaceEntity $workspace,
        Model $model,
    ): bool {
        return $this->chargeForDataUnits
            && $this->reservations->isBillable($workspace, $model);
    }

    private function model(): Model
    {
        return new Model($this->embeddingModel);
    }
}
