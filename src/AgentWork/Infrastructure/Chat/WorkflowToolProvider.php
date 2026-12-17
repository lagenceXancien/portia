<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use AgentWork\Application\{AgentQuestions, ProjectDocuments};
use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\{DynamicToolProviderInterface, ToolInterface};
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Services\{ProcessRuns, ProcessTemplates};

/** The Chat's workflows (lot 11.1 of « Projets ») and its project's files (essai 17/12): offered in every conversation. */
final class WorkflowToolProvider implements DynamicToolProviderInterface
{
    public function __construct(
        private ProcessRuns $runs,
        private ProcessTemplates $templates,
        private ?\AgentWork\Application\AgentApprovals $approvals = null,
        private ?AgentQuestions $questions = null,
        private ?ProjectDocuments $documents = null,
        private ?EntityManagerInterface $em = null,
    ) {
    }

    public function getToolsForMessage(MessageEntity $message): iterable
    {
        foreach ([WorkflowTool::KEY, ProjectFilesTool::KEY] as $key) {
            $tool = $this->find($key);
            if ($tool !== null) {
                yield $key => $tool;
            }
        }
    }

    public function find(string $key): ?ToolInterface
    {
        return match (true) {
            $key === WorkflowTool::KEY => new WorkflowTool($this->runs, $this->templates, $this->approvals, $this->questions, $this->documents),
            $key === ProjectFilesTool::KEY && $this->documents !== null && $this->em !== null => new ProjectFilesTool($this->documents, $this->em),
            default => null,
        };
    }

    public function owns(string $key): bool
    {
        return in_array($key, [WorkflowTool::KEY, ProjectFilesTool::KEY], true);
    }
}
