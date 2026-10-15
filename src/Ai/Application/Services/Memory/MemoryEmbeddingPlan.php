<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Billing\Domain\Services\CreditReservationHandle;

/**
 * Every reservation needed by one semantic recall is acquired before the
 * first provider call. Partial credit availability therefore degrades to the
 * lexical path without spending anything.
 */
final readonly class MemoryEmbeddingPlan
{
    /**
     * @param array<string,CreditReservationHandle|null> $memoryReservations
     */
    public function __construct(
        private array $memoryReservations,
        public ?CreditReservationHandle $queryReservation,
    ) {
    }

    public function forMemory(
        string $memoryId,
    ): ?CreditReservationHandle {
        return $this->memoryReservations[$memoryId] ?? null;
    }

    /**
     * @return list<CreditReservationHandle>
     */
    public function reservations(): array
    {
        $reservations = array_values(array_filter(
            $this->memoryReservations,
            static fn(
                ?CreditReservationHandle $reservation,
            ): bool => $reservation !== null,
        ));
        if ($this->queryReservation !== null) {
            $reservations[] = $this->queryReservation;
        }

        return $reservations;
    }
}
