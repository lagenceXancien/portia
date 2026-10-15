<?php

declare(strict_types=1);

namespace Rag\Application\Contracts;

use Shared\Domain\ValueObjects\Id;

interface ManagedRagProviderInterface
{
    public function ensureAssistant(
        Id $workspaceId,
        string $opaqueName,
        string $region,
    ): RagAssistantReference;

    public function upsertFile(
        Id $workspaceId,
        RagAssistantReference $assistant,
        RagFileUpsert $file,
    ): RagProviderOperation;

    public function deleteFile(
        Id $workspaceId,
        RagAssistantReference $assistant,
        string $providerFileId,
    ): RagProviderOperation;

    public function deleteAssistant(
        Id $workspaceId,
        RagAssistantReference $assistant,
    ): void;

    public function describeOperation(
        Id $workspaceId,
        RagAssistantReference $assistant,
        string $operationId,
    ): RagProviderOperation;

    /** @return list<RagProviderOperation> */
    public function listOperations(
        Id $workspaceId,
        RagAssistantReference $assistant,
        ?string $status = null,
        int $maxPages = 3,
        int $maxItems = 100,
    ): array;

    public function retrieveContext(
        Id $workspaceId,
        RagAssistantReference $assistant,
        RagContextQuery $query,
    ): RagContextResult;
}
