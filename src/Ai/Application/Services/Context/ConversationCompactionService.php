<?php

declare(strict_types=1);

namespace Ai\Application\Services\Context;

use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\ConversationCompactionRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Billing\Domain\Services\CreditReservationService;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Generates and persists structured, recursive compaction checkpoints for long
 * conversations.
 *
 * Security & product invariants enforced here:
 * - Never mutates or deletes persisted MessageEntity rows.
 * - Respects ApprovedKnowledgeModelPolicy when the conversation uses AX Brain
 *   workspace knowledge (falls back to the active approved chat model or skips).
 * - Strips raw `search_workspace_knowledge` tool JSON payloads before feeding
 *   the transcript to the compactor so restricted passages never leak into
 *   user-inspectable summaries.
 * - Respects `option.billing.charge_for_compaction` (default false) and BYOK.
 */
final class ConversationCompactionService
{
    private const DEFAULT_MODEL = 'openrouter/openai/gpt-6-luna';
    private const MAX_SUMMARY_OUTPUT_TOKENS = 2500;
    private const MAX_TRANSCRIPT_CHARS = 160000;
    private const MIN_MESSAGES_MANUAL = 4;

    private const SYSTEM_PROMPT = <<<'PROMPT'
You are a precision conversation compactor for Avatawork.
Your job is to compress the earlier portion of a conversation into a dense, accurate,
structured working checkpoint so the assistant can continue seamlessly without losing
any critical requirement, decision, fact, or deliverable reference.

Output strictly in the conversation's primary language, using these exact 5 Markdown sections:

## 1. Objectif & contraintes
State the user's overarching goal, explicit constraints, tone/format preferences, and language rules.

## 2. Décisions actées & pistes écartées
List finalized decisions AND rejected alternatives (briefly stating why, so the
assistant never repeats discarded ideas).

## 3. Livrables, artefacts & références
Preserve exact titles, IDs, filenames, URLs, Canvas artifact names, editor document
references, work folders, and completed Agent deliverables mentioned in the conversation.

## 4. Faits, chiffres & paramètres clés
Preserve exact verified figures, dates, names, technical parameters, code symbols,
and user-provided data. Never invent or approximate numbers.

## 5. État en cours & prochaines étapes
Summarize where the work currently stands, open questions, and the immediate next step.

Rules:
- Be concise and information-dense (target 300-900 words).
- If a <previous_summary> is provided, merge it faithfully with the new messages so
  nothing important from the beginning of the conversation is dropped.
- Never fabricate details not present in the transcript.
- Output ONLY the 5 Markdown sections, with no preamble or meta-commentary.
PROMPT;

    private ApprovedKnowledgeModelPolicy $knowledgeModels;
    private TokenEstimator $estimator;
    private ToolOutputMicroCompactor $microCompactor;
    private ConversationBranchWalker $walker;
    private ModelContextBudget $budgets;

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private ConversationCompactionRepositoryInterface $compactions,
        ?ModelContextBudget $budgets = null,
        ?TokenEstimator $estimator = null,
        ?ToolOutputMicroCompactor $microCompactor = null,
        ?ConversationBranchWalker $walker = null,
        ?ApprovedKnowledgeModelPolicy $knowledgeModels = null,
        private ?CreditReservationService $reservations = null,
        private ?LoggerInterface $logger = null,
        #[Inject('option.features.compaction.model')]
        private ?string $configuredModel = null,
        #[Inject('option.features.titler.model')]
        private ?string $titlerModel = null,
        #[Inject('option.billing.charge_for_compaction')]
        private bool $chargeForCompaction = false,
        #[Inject('option.features.chat.compaction_enabled')]
        private bool $enabled = true,
    ) {
        $this->budgets = $budgets ?? new ModelContextBudget();
        $this->estimator = $estimator ?? new TokenEstimator();
        $this->microCompactor = $microCompactor ?? new ToolOutputMicroCompactor();
        $this->walker = $walker ?? new ConversationBranchWalker();
        $this->knowledgeModels = $knowledgeModels ?? new ApprovedKnowledgeModelPolicy();
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function needsAutoCompaction(
        ConversationEntity $conversation,
        MessageEntity $leaf,
        Model $activeModel,
    ): bool {
        if (!$this->enabled) {
            return false;
        }

        $snapshots = $this->compactions->forConversation($conversation);
        $builder = new WorkingContextBuilder(
            budgets: $this->budgets,
            estimator: $this->estimator,
            compactor: $this->microCompactor,
            walker: $this->walker,
        );

        return $builder->build(
            $leaf,
            model: $activeModel,
            checkpointsOverride: $snapshots,
        )->shouldCriticalCompact;
    }

    /**
     * Automatically compacts the branch before generation when the uncompacted
     * portion crosses the critical budget threshold. Never throws on provider
     * errors so a chat turn is never blocked by compaction failure.
     */
    public function compactIfNeeded(
        ConversationEntity $conversation,
        MessageEntity $leaf,
        Model $activeModel,
        string $correlationId,
    ): ?ConversationCompactionEntity {
        if (!$this->enabled) {
            return null;
        }

        $existingEntities = $this->compactions->findByConversation($conversation);
        $snapshots = [];
        $entitiesById = [];
        foreach ($existingEntities as $entity) {
            $snap = $entity->toSnapshot();
            $snapshots[$snap->upToMessageId] = $snap;
            $entitiesById[$snap->id] = $entity;
        }

        $builder = new WorkingContextBuilder(
            budgets: $this->budgets,
            estimator: $this->estimator,
            compactor: $this->microCompactor,
            walker: $this->walker,
        );
        $context = $builder->build(
            $leaf,
            model: $activeModel,
            checkpointsOverride: $snapshots,
        );

        if (!$context->shouldCriticalCompact) {
            return null;
        }

        try {
            return $this->runCompaction(
                $conversation,
                $leaf,
                $activeModel,
                ConversationCompactionEntity::TRIGGER_AUTO,
                $correlationId,
                $snapshots,
                $entitiesById,
            );
        } catch (Throwable $error) {
            $this->logger?->warning('Automatic conversation compaction failed; continuing with windowed history.', [
                'conversation_id' => (string) $conversation->getId(),
                'model' => $activeModel->value,
                'exception' => $error,
            ]);

            return null;
        }
    }

    /**
     * Explicitly compacts the active branch (triggered by `/compact` or the UI
     * menu button). Returns null when there are too few uncompacted messages to
     * compress meaningfully.
     */
    public function compactManually(
        ConversationEntity $conversation,
        MessageEntity $leaf,
        Model $activeModel,
        string $correlationId,
    ): ?ConversationCompactionEntity {
        $existingEntities = $this->compactions->findByConversation($conversation);
        $snapshots = [];
        $entitiesById = [];
        foreach ($existingEntities as $entity) {
            $snap = $entity->toSnapshot();
            $snapshots[$snap->upToMessageId] = $snap;
            $entitiesById[$snap->id] = $entity;
        }

        return $this->runCompaction(
            $conversation,
            $leaf,
            $activeModel,
            ConversationCompactionEntity::TRIGGER_MANUAL,
            $correlationId,
            $snapshots,
            $entitiesById,
        );
    }

    /**
     * @param array<string, CompactionSnapshot> $snapshots
     * @param array<string, ConversationCompactionEntity> $entitiesById
     */
    private function runCompaction(
        ConversationEntity $conversation,
        MessageEntity $leaf,
        Model $activeModel,
        string $triggerType,
        string $correlationId,
        array $snapshots,
        array $entitiesById,
    ): ?ConversationCompactionEntity {
        $walk = $this->walker->walk($leaf, $snapshots);
        $messages = $walk->messagesAfterCheckpoint;
        $previousSnapshot = $walk->checkpoint;
        $previousEntity = $previousSnapshot !== null
            ? ($entitiesById[$previousSnapshot->id] ?? null)
            : null;

        $budget = $this->budgets->forModel($activeModel);
        $cutIndex = $this->chooseCutIndex($messages, $budget, $triggerType);
        if ($cutIndex === null) {
            return null;
        }

        $toCompact = array_slice($messages, 0, $cutIndex + 1);
        $upToMessage = $toCompact[count($toCompact) - 1];

        $compactionModel = $this->resolveCompactionModel($conversation, $activeModel);
        if ($compactionModel === null) {
            $this->logger?->info('Skipping conversation compaction: no approved knowledge model available.', [
                'conversation_id' => (string) $conversation->getId(),
            ]);

            return null;
        }

        $transcript = $this->renderTranscript($previousSnapshot, $toCompact);
        if ($transcript === '') {
            return null;
        }

        /** @var TextCompletionServiceInterface $service */
        $service = $this->factory->create(
            TextCompletionServiceInterface::class,
            $compactionModel,
        );

        $workspace = $conversation->getWorkspace();
        $reservation = null;
        if ($this->chargeForCompaction && $this->reservations !== null) {
            $reservation = $this->reservations->reserve(
                $workspace,
                new CreditCount(1),
                $compactionModel,
                'compaction',
                $correlationId,
            );
        }

        try {
            $response = $service->complete(
                $compactionModel,
                self::SYSTEM_PROMPT,
                $transcript,
                self::MAX_SUMMARY_OUTPUT_TOKENS,
            );

            $summary = trim($response->text);
            if ($summary === '') {
                $this->reservations?->release($reservation, $workspace);

                return null;
            }

            $billedCost = $this->chargeForCompaction ? $response->cost : new CreditCount(0);
            if ($this->chargeForCompaction) {
                $this->reservations?->settle(
                    $reservation,
                    $workspace,
                    $billedCost,
                    $compactionModel,
                );
                if ((float) $billedCost->value > 0) {
                    $conversation->addCost($billedCost);
                }
            }

            $cumulativeCount = ($previousSnapshot?->compactedMessageCount ?? 0) + count($toCompact);
            $summaryTokens = $this->estimator->estimateText($summary);

            $entity = new ConversationCompactionEntity(
                conversation: $conversation,
                upToMessage: $upToMessage,
                summaryText: $summary,
                summaryTokens: $summaryTokens,
                compactedMessageCount: $cumulativeCount,
                model: $compactionModel,
                triggerType: $triggerType,
                cost: $billedCost,
                previousCompaction: $previousEntity,
            );

            $this->compactions->add($entity);
            $this->compactions->flush();

            return $entity;
        } catch (Throwable $error) {
            $this->reservations?->release($reservation, $workspace);
            throw $error;
        }
    }

    /**
     * Chooses the last index in `$messages` to include in the compaction
     * checkpoint, leaving a clean recent tail untouched.
     *
     * @param list<MessageEntity> $messages
     */
    private function chooseCutIndex(
        array $messages,
        ContextBudget $budget,
        string $triggerType,
    ): ?int {
        $count = count($messages);
        if ($triggerType === ConversationCompactionEntity::TRIGGER_MANUAL) {
            if ($count < self::MIN_MESSAGES_MANUAL) {
                return null;
            }

            // Keep the latest 2 messages untouched when possible so the active
            // exchange stays verbatim right after the checkpoint.
            $keepCount = $count >= 6 ? 2 : 1;

            return $count - $keepCount - 1;
        }

        $minKeep = max(2, $budget->minRecentMessages);
        if ($count <= $minKeep + 1) {
            return null;
        }

        $keptTokens = 0;
        $keptCount = 0;
        $cutIndex = $count - 1;

        for ($i = $count - 1, $distance = 0; $i >= 0; $i--, $distance++) {
            $tokens = $this->estimator->estimateMessage($messages[$i], $this->microCompactor, $distance);
            if ($keptCount >= $minKeep && ($keptTokens + $tokens) > $budget->recentKeepTokens) {
                $cutIndex = $i;
                break;
            }

            $keptTokens += $tokens;
            $keptCount++;
            $cutIndex = $i - 1;
        }

        return $cutIndex >= 1 ? $cutIndex : null;
    }

    private function resolveCompactionModel(
        ConversationEntity $conversation,
        Model $activeModel,
    ): ?Model {
        $configured = trim((string) ($this->configuredModel ?: $this->titlerModel ?: self::DEFAULT_MODEL));
        $candidate = new Model($configured !== '' ? $configured : self::DEFAULT_MODEL);

        if (!$this->conversationUsesKnowledge($conversation)) {
            return $candidate;
        }

        if ($this->knowledgeModels->allows($candidate)) {
            return $candidate;
        }

        if ($this->knowledgeModels->allows($activeModel)) {
            return $activeModel;
        }

        return null;
    }

    private function conversationUsesKnowledge(ConversationEntity $conversation): bool
    {
        if (
            $conversation->getMeta('ax_brain_knowledge_used') === true
            || $conversation->getMeta(ApprovedKnowledgeModelPolicy::DOCUMENTS_READ_META) === true
        ) {
            return true;
        }

        foreach ($conversation->getMessages() as $message) {
            foreach ($message->getParts()->all() as $part) {
                if ($part instanceof ToolPart && $part->name === WorkspaceKnowledgeCitationGuard::TOOL) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<MessageEntity> $messages
     */
    private function renderTranscript(?CompactionSnapshot $previous, array $messages): string
    {
        $blocks = [];

        if ($previous !== null && trim($previous->summaryText) !== '') {
            $blocks[] = "<previous_summary>\n" . trim($previous->summaryText) . "\n</previous_summary>";
        }

        $total = count($messages);
        foreach ($messages as $index => $message) {
            $role = strtoupper($message->getRole()->value);
            $lines = [];

            $text = trim((string) ($message->getModelText() ?? ''));
            if ($text !== '') {
                $lines[] = $text;
            }

            $quote = trim((string) ($message->getQuote()->value ?? ''));
            if ($quote !== '') {
                $lines[] = '[Quoted passage] ' . $quote;
            }

            foreach ($message->getParts()->all() as $part) {
                if (!$part instanceof ToolPart || $part->result === null) {
                    continue;
                }

                // Never include raw workspace knowledge JSON passages in a summary.
                if ($part->name === WorkspaceKnowledgeCitationGuard::TOOL) {
                    $lines[] = '[Tool: search_workspace_knowledge — verified citations remain in assistant answer]';
                    continue;
                }

                // Treat all compacted turns as aged so huge tool payloads don't
                // crowd out human decisions in the compactor's input.
                $distance = ($total - $index) + ToolOutputMicroCompactor::DEFAULT_RECENT_TURNS;
                $projected = $this->microCompactor->projectResult($part, $distance) ?? '';
                if (mb_strlen($projected) > 1500) {
                    $projected = mb_substr($projected, 0, 1500) . '...';
                }
                $lines[] = sprintf('[Tool %s result]: %s', $part->name, $projected);
            }

            if ($lines !== []) {
                $blocks[] = $role . ":\n" . implode("\n", $lines);
            }
        }

        $transcript = implode("\n\n---\n\n", $blocks);
        if (mb_strlen($transcript) > self::MAX_TRANSCRIPT_CHARS) {
            $transcript = mb_substr($transcript, 0, self::MAX_TRANSCRIPT_CHARS)
                . "\n\n[Transcript truncated to compactor input cap]";
        }

        return trim($transcript);
    }
}
