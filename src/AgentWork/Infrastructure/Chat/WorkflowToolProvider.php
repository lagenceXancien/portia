<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\{DynamicToolProviderInterface, ToolInterface};
use Presentation\Services\{ProcessRuns, ProcessTemplates};

/** The Chat's workflows (lot 11.1 of « Projets »): offered in every conversation, Agents or not. */
final class WorkflowToolProvider implements DynamicToolProviderInterface
{
    public function __construct(private ProcessRuns $runs, private ProcessTemplates $templates, private ?\AgentWork\Application\AgentApprovals $approvals = null)
    {
    }

    public function getToolsForMessage(MessageEntity $message): iterable
    {
        yield WorkflowTool::KEY => new WorkflowTool($this->runs, $this->templates, $this->approvals);
    }

    public function find(string $key): ?ToolInterface
    {
        return $key === WorkflowTool::KEY ? new WorkflowTool($this->runs, $this->templates, $this->approvals) : null;
    }

    public function owns(string $key): bool
    {
        return $key === WorkflowTool::KEY;
    }
}
