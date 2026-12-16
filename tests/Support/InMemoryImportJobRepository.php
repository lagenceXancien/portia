<?php

declare(strict_types=1);

namespace Tests\Support;

use ArrayIterator;
use Import\Domain\Entities\ImportJobEntity;
use Import\Domain\Exceptions\ImportJobNotFoundException;
use Import\Domain\Repositories\ImportJobRepositoryInterface;
use Import\Domain\ValueObjects\ImportJobStatus;
use Import\Domain\ValueObjects\SortParameter;
use Iterator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Import jobs kept in memory, filtered by status as the scheduled task needs. */
final class InMemoryImportJobRepository implements ImportJobRepositoryInterface
{
    /** @var list<ImportJobEntity> */
    private array $jobs;

    private ?ImportJobStatus $status = null;

    /** @param list<ImportJobEntity> $jobs Shared with the caller: jobs added later are seen too. */
    public function __construct(array &$jobs)
    {
        $this->jobs = &$jobs;
    }

    public function add(ImportJobEntity $job): static
    {
        $this->jobs[] = $job;

        return $this;
    }

    public function remove(ImportJobEntity $job): static
    {
        $this->jobs = array_values(array_filter(
            $this->jobs,
            static fn (ImportJobEntity $known): bool => $known !== $job,
        ));

        return $this;
    }

    public function ofId(Id $id): ImportJobEntity
    {
        foreach ($this->jobs as $job) {
            if ($job->getId()->getValue()->equals($id->getValue())) {
                return $job;
            }
        }

        throw new ImportJobNotFoundException($id);
    }

    public function filterByStatus(ImportJobStatus $status): static
    {
        $filtered = clone $this;
        $filtered->status = $status;

        return $filtered;
    }

    public function filterByWorkspace(WorkspaceEntity|Id $workspace): static
    {
        return $this;
    }

    public function filterByUser(UserEntity|Id $user): static
    {
        return $this;
    }

    public function sort(SortDirection $dir, ?SortParameter $sortParameter = null): static
    {
        return $this;
    }

    public function startingAfter(ImportJobEntity $cursor): Iterator
    {
        return $this->getIterator();
    }

    public function endingBefore(ImportJobEntity $cursor): Iterator
    {
        return $this->getIterator();
    }

    public function getIterator(): Iterator
    {
        $status = $this->status;

        return new ArrayIterator(array_values(array_filter(
            $this->jobs,
            static fn (ImportJobEntity $job): bool => $status === null || $job->getStatus() === $status,
        )));
    }

    public function slice(int $start, int $size = 20): self
    {
        return $this;
    }

    public function count(): int
    {
        return iterator_count($this->getIterator());
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}
