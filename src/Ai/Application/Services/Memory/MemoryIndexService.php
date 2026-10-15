<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lazily indexes private memories without blocking chat on bulk backlogs.
 */
class MemoryIndexService
{
    public const DEFAULT_MAX_EMBEDDINGS = 25;
    public const CANDIDATE_SCAN_LIMIT = MaxResults::MAX;

    private ?MemoryIndexBatchService $batch = null;

    public function __construct(
        private MemoryCandidateStore $candidates,
        private MemoryVectorIndexService $vectors,
        ?MemoryIndexBatchService $batch = null,
    ) {
        $this->batch = $batch ?? new MemoryIndexBatchService();
    }

    public function ensureIndexed(
        UserEntity $user,
        WorkspaceEntity $workspace,
        int $maxEmbeddings = self::DEFAULT_MAX_EMBEDDINGS,
    ): MemoryIndexResult {
        return $this->ensureIndexedUsing(
            $user,
            $workspace,
            fn(MemoryEntity $memory) =>
                $this->vectors->index($memory),
            $maxEmbeddings,
        );
    }

    /**
     * @param callable(MemoryEntity):\Billing\Domain\ValueObjects\CreditCount $indexer
     */
    public function ensureIndexedWith(
        UserEntity $user,
        WorkspaceEntity $workspace,
        callable $indexer,
        int $maxEmbeddings = self::DEFAULT_MAX_EMBEDDINGS,
    ): MemoryIndexResult {
        return $this->ensureIndexedUsing(
            $user,
            $workspace,
            $indexer,
            $maxEmbeddings,
        );
    }

    public function vectors(): MemoryVectorIndexService
    {
        return $this->vectors;
    }

    public function drop(MemoryEntity $memory): void
    {
        $this->vectors->drop($memory);
    }

    public static function parseMemoryId(string $content): ?string
    {
        if (
            preg_match(
                '/\[\[memory_id:([^\]]+)\]\]/',
                $content,
                $matches,
            ) === 1
        ) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * @return iterable<MemoryEntity>
     */
    public function candidates(
        UserEntity $user,
        WorkspaceEntity $workspace,
        ?int $limit = null,
    ): iterable {
        return $this->candidates->find(
            $user,
            $workspace,
            $limit,
        );
    }

    /**
     * @param callable(MemoryEntity):\Billing\Domain\ValueObjects\CreditCount $indexer
     */
    private function ensureIndexedUsing(
        UserEntity $user,
        WorkspaceEntity $workspace,
        callable $indexer,
        int $maxEmbeddings,
    ): MemoryIndexResult {
        $result = ($this->batch ??= new MemoryIndexBatchService())->process(
            $this->candidates($user, $workspace),
            $indexer,
            max(0, $maxEmbeddings),
        );
        if ($result->indexed > 0 || $result->errors > 0) {
            $this->candidates->flush();
        }

        return $result;
    }
}
