<?php

declare(strict_types=1);

namespace Rag\Domain\Repositories;

use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\ValueObjects\RagProvider;
use Shared\Domain\ValueObjects\Id;

interface RagWorkspaceConnectionRepositoryInterface
{
    public function add(RagWorkspaceConnectionEntity $connection): void;
    public function findForWorkspace(Id $workspaceId, RagProvider $provider): ?RagWorkspaceConnectionEntity;
    /** @return list<RagWorkspaceConnectionEntity> */
    public function listAll(int $limit = 200): array;
    /** @return list<RagWorkspaceConnectionEntity> */
    public function listEnabledAfter(?Id $afterId, int $limit = 50): array;
}
