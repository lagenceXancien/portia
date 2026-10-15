<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Throwable;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;

final class WatchSignalPersister
{
    public function __construct(
        private WatchSignalRepositoryInterface $signals,
        private WatchSignalHydrator $hydrator,
    ) {
    }

    /** @param list<array<string,mixed>> $rows */
    public function persist(
        WatchEntity $watch,
        WatchRunEntity $run,
        array $rows,
    ): WatchSignalPersistenceResult {
        $persisted = 0;
        $retained = [];
        $editable = [];
        $known = [];
        foreach ($rows as $row) {
            $semanticKey = (string) ($row['semantic_key'] ?? '');
            // Known before the duplicate filter: a signal already stored by an
            // earlier run is still what this run looked at, and the briefing
            // must be able to say so.
            try {
                $known[] = (new WatchSignalRowDecoder())->decode($row)->corroborated();
            } catch (Throwable) {
            }
            if (!$this->shouldPersist($run, $semanticKey)) {
                continue;
            }
            $signal = $this->hydrator->hydrate($watch, $run, $row);
            $this->signals->add($signal->entity);
            ++$persisted;
            if ($signal->retained === null) {
                continue;
            }
            $retained[] = $signal->retained;
            $editable[] = [$signal->retained, $signal->entity];
        }
        $this->signals->flush();

        return new WatchSignalPersistenceResult(
            $persisted,
            $retained,
            $editable,
            $known,
        );
    }

    private function shouldPersist(
        WatchRunEntity $run,
        string $semanticKey,
    ): bool {
        if ($semanticKey === '') {
            return false;
        }

        return $this->signals
            ->findByRunSemantic($run, $semanticKey) === null;
    }
}
