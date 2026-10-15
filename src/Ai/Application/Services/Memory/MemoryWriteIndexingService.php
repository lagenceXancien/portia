<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Fail-soft automatic indexing used by memory writes.
 */
final class MemoryWriteIndexingService
{
    public function __construct(
        private MemoryIndexService $index,
        private ?MemoryEmbeddingBillingService $billing = null,
    ) {
    }

    public function index(MemoryEntity $memory): CreditCount
    {
        if ($this->billing === null) {
            return new CreditCount(0);
        }

        try {
            return $this->billing->indexMemory(
                $memory,
                $this->index,
            );
        } catch (Throwable) {
            return new CreditCount(0);
        }
    }

    public function drop(MemoryEntity $memory): void
    {
        $this->index->drop($memory);
    }

    /**
     * @return iterable<MemoryEntity>
     */
    public function candidates(
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): iterable {
        return $this->index->candidates($user, $workspace);
    }
}
