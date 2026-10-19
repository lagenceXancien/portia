<?php

declare(strict_types=1);

namespace Access\Domain\Repositories;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

interface ResourceAccessGrantRepositoryInterface extends RepositoryInterface
{
    public function add(ResourceAccessGrantEntity $grant): static;

    public function remove(ResourceAccessGrantEntity $grant): static;

    /** @return list<ResourceAccessGrantEntity> */
    public function ofResource(ResourceType $type, Id $resourceId): array;

    public function findOne(
        ResourceType $type,
        Id $resourceId,
        PrincipalType $principalType,
        Id $principalId,
        string $originKey = ResourceAccessGrantEntity::DIRECT_ORIGIN,
    ): ?ResourceAccessGrantEntity;

    /** @return list<ResourceAccessGrantEntity> */
    public function ofWorkspace(WorkspaceEntity $workspace): array;

    /** @return list<ResourceAccessGrantEntity> */
    public function ofOrigin(string $originKey): array;

    public function removeOrigin(string $originKey): int;

    public function removeDirectUser(WorkspaceEntity $workspace, Id $userId): int;
}
