<?php

declare(strict_types=1);

namespace Rag\Domain\Repositories;

use Rag\Domain\Entities\RagAssistantBindingEntity;
use Shared\Domain\ValueObjects\Id;

interface RagAssistantBindingRepositoryInterface
{
    public function add(RagAssistantBindingEntity $assistant): void;
    public function findForWorkspace(Id $workspaceId): ?RagAssistantBindingEntity;
    public function findForWorkspaceAndName(Id $workspaceId, string $assistantName): ?RagAssistantBindingEntity;
    /** @return list<RagAssistantBindingEntity> */
    public function listAll(int $limit = 200): array;
}
