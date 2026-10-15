<?php

declare(strict_types=1);

namespace Rag\Domain\Repositories;

use DateTimeImmutable;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Shared\Domain\ValueObjects\Id;

interface RagRemoteOperationRepositoryInterface
{
    public function add(RagRemoteOperationEntity $operation): void;
    public function findForWorkspaceAndIdempotency(Id $workspaceId, string $key): ?RagRemoteOperationEntity;
    /** @return list<RagRemoteOperationEntity> */
    public function findDueForWorkspace(Id $workspaceId, DateTimeImmutable $now, int $limit): array;
}
