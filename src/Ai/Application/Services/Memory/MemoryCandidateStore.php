<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\SortParameter;
use Ai\Domain\ValueObjects\Visibility;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Repository query dedicated to private memory indexing candidates.
 */
final class MemoryCandidateStore
{
    public function __construct(
        private LibraryItemRepositoryInterface $repository,
    ) {
    }

    /**
     * @return iterable<MemoryEntity>
     */
    public function find(
        UserEntity $user,
        WorkspaceEntity $workspace,
        ?int $limit = null,
    ): iterable {
        return $this->repository
            ->filterByWorkspace($workspace)
            ->filterByUser($user, Visibility::PRIVATE)
            ->filterByType(ItemType::MEMORY)
            // What an Agent remembers is its own: the Chat neither tells it nor merges with it.
            ->excludeMetaKey('memory_agent')
            ->sort(
                SortDirection::DESC,
                SortParameter::CREATED_AT,
            )
            ->setMaxResults(
                new MaxResults(
                    $limit ?? MemoryIndexService::CANDIDATE_SCAN_LIMIT,
                ),
            );
    }

    public function flush(): void
    {
        $this->repository->flush();
    }
}
