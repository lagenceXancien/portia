<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Infrastructure\Services\Tools\{DynamicToolProviderInterface, ToolInterface};
use Presentation\Services\ProcessRuns;
use WorkFolder\Domain\Repositories\{WorkFolderRepositoryInterface, WorkFolderTaskRepositoryInterface};

/**
 * Exposes `suggest_follow_ups` in every Chat conversation so the LLM can propose
 * tailored follow-up actions that the server validates and builds into real clickable UI actions.
 */
final class FollowUpToolProvider implements DynamicToolProviderInterface
{
    public function __construct(
        private ProcessRuns $runs,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $items,
    ) {
    }

    public function getToolsForMessage(MessageEntity $message): iterable
    {
        yield SuggestFollowUpsTool::KEY => $this->tool();
    }

    public function find(string $key): ?ToolInterface
    {
        return $key === SuggestFollowUpsTool::KEY ? $this->tool() : null;
    }

    public function owns(string $key): bool
    {
        return $key === SuggestFollowUpsTool::KEY;
    }

    private function tool(): SuggestFollowUpsTool
    {
        return new SuggestFollowUpsTool($this->runs, $this->folders, $this->tasks, $this->items);
    }
}
