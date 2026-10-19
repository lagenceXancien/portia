<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Throwable;

/**
 * Runs a bounded fail-soft indexing batch and reports its exact outcome.
 */
final class MemoryIndexBatchService
{
    /**
     * @param iterable<MemoryEntity> $memories
     * @param callable(MemoryEntity):CreditCount $indexer
     */
    public function process(
        iterable $memories,
        callable $indexer,
        int $limit,
    ): MemoryIndexResult {
        if ($limit <= 0) {
            return $this->result(0, 0, 0, new CreditCount(0));
        }

        $total = 0;
        $indexed = 0;
        $errors = 0;
        $cost = new CreditCount(0);
        foreach ($memories as $memory) {
            $total++;
            if (!$memory->needsIndexing()) {
                continue;
            }
            if ($indexed >= $limit) {
                break;
            }
            try {
                $cost = new CreditCount(
                    (float) $cost->value
                        + (float) $indexer($memory)->value,
                );
                $indexed++;
            } catch (Throwable) {
                $errors++;
            }
        }

        return $this->result($total, $indexed, $errors, $cost);
    }

    private function result(
        int $total,
        int $indexed,
        int $errors,
        CreditCount $cost,
    ): MemoryIndexResult {
        $status = 'fresh';
        if ($errors > 0) {
            $status = 'partial';
        } elseif ($indexed > 0) {
            $status = 'updated';
        }

        return new MemoryIndexResult(
            $status,
            $total,
            $indexed,
            $errors,
            $cost,
        );
    }
}
