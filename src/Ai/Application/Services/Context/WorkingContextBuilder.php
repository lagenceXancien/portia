<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\ToolPart;

/**
 * Builds the provider-agnostic WorkingContext for a conversation turn:
 * 1. Walks the active branch up to the closest compaction checkpoint.
 * 2. Applies projection-only micro-compaction to aged ToolPart outputs.
 * 3. Selects messages from newest to oldest within the model's real token budget.
 */
final class WorkingContextBuilder
{
    /** Hard safety bound when no explicit maxMessages cap is requested. */
    public const DEFAULT_MAX_UNCOMPACTED_MESSAGES = 200;

    private ModelContextBudget $budgets;
    private TokenEstimator $estimator;
    private ToolOutputMicroCompactor $compactor;
    private ConversationBranchWalker $walker;

    public function __construct(
        ?ModelContextBudget $budgets = null,
        ?TokenEstimator $estimator = null,
        ?ToolOutputMicroCompactor $compactor = null,
        ?ConversationBranchWalker $walker = null,
        private ?CompactionSnapshotProviderInterface $checkpoints = null,
    ) {
        $this->budgets = $budgets ?? new ModelContextBudget();
        $this->estimator = $estimator ?? new TokenEstimator();
        $this->compactor = $compactor ?? new ToolOutputMicroCompactor();
        $this->walker = $walker ?? new ConversationBranchWalker();
    }

    /**
     * @param array<string, CompactionSnapshot>|null $checkpointsOverride
     */
    public function build(
        MessageEntity $leaf,
        ?Model $model = null,
        ?int $maxContextTokens = null,
        ?int $maxMessages = null,
        int $reservedSystemTokens = 0,
        ?array $checkpointsOverride = null,
        bool $countImages = true,
    ): WorkingContext {
        $budget = $this->budgets->forModel(
            $model,
            $reservedSystemTokens,
            $maxContextTokens,
        );

        $checkpoints = $checkpointsOverride
            ?? ($this->checkpoints !== null
                ? $this->checkpoints->forConversation($leaf->getConversation())
                : $leaf->getConversation()->getCompactionSnapshots());

        $walk = $this->walker->walk($leaf, $checkpoints);
        $branchMessages = $walk->messagesAfterCheckpoint;
        $checkpoint = $walk->checkpoint;

        $checkpointTokens = $checkpoint !== null
            ? max(
                $checkpoint->summaryTokens,
                $this->estimator->estimateText($checkpoint->summaryText) + 40,
            )
            : 0;

        $effectiveCap = $maxMessages !== null
            ? max(1, $maxMessages)
            : self::DEFAULT_MAX_UNCOMPACTED_MESSAGES;

        $selectedReversed = [];
        $distancesFromLeaf = [];
        $usedTokens = $checkpointTokens;
        $microCompactedToolCount = 0;
        $droppedOlderMessages = false;

        $totalBranch = count($branchMessages);
        for ($i = $totalBranch - 1, $distance = 0; $i >= 0; $i--, $distance++) {
            $msg = $branchMessages[$i];
            $msgTokens = $this->estimator->estimateMessage(
                $msg,
                $this->compactor,
                $distance,
                $countImages,
            );

            if ($selectedReversed !== []) {
                if (count($selectedReversed) >= $effectiveCap) {
                    $droppedOlderMessages = true;
                    break;
                }

                if ($usedTokens + $msgTokens > $budget->effectiveInputBudget) {
                    $droppedOlderMessages = true;
                    break;
                }
            }

            $selectedReversed[] = $msg;
            $distancesFromLeaf[(string) $msg->getId()->getValue()] = $distance;
            $usedTokens += $msgTokens;

            foreach ($msg->getParts()->all() as $part) {
                if ($part instanceof ToolPart && $this->compactor->wasCompacted($part, $distance)) {
                    $microCompactedToolCount++;
                }
            }
        }

        $selected = array_reverse($selectedReversed);

        $hasEnoughToCompact = $totalBranch >= ($budget->minRecentMessages + 2);
        $shouldAutoCompact = $hasEnoughToCompact
            && ($droppedOlderMessages || $usedTokens >= $budget->autoCompactThreshold);
        $shouldCriticalCompact = $hasEnoughToCompact
            && ($droppedOlderMessages || $usedTokens >= $budget->criticalCompactThreshold);

        return new WorkingContext(
            messages: $selected,
            distancesFromLeaf: $distancesFromLeaf,
            checkpoint: $checkpoint,
            estimatedHistoryTokens: $usedTokens,
            budget: $budget,
            microCompactedToolCount: $microCompactedToolCount,
            droppedOlderMessages: $droppedOlderMessages,
            shouldAutoCompact: $shouldAutoCompact,
            shouldCriticalCompact: $shouldCriticalCompact,
            uncompactedBranchMessageCount: $totalBranch,
            compactor: $this->compactor,
        );
    }

    public function estimator(): TokenEstimator
    {
        return $this->estimator;
    }

    public function compactor(): ToolOutputMicroCompactor
    {
        return $this->compactor;
    }

    public function budgets(): ModelContextBudget
    {
        return $this->budgets;
    }

    public function walker(): ConversationBranchWalker
    {
        return $this->walker;
    }
}
