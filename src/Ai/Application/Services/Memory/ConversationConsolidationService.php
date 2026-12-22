<?php

declare(strict_types=1);

namespace Ai\Application\Services\Memory;

use Ai\Application\Services\Context\ConversationBranchWalker;
use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\ConversationSummaryEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\ConversationSummaryRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\MemoryKind;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use DateTimeImmutable;
use Easy\Container\Attributes\Inject;
use Psr\Log\LoggerInterface;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;
use Throwable;

/**
 * Post-conversation asynchronous consolidation ("Auto-Dream" for Chat):
 *
 * 1. Produces/updates an episodic `ConversationSummaryEntity` for `chat_history`
 *    v2 relevance search across months of discussions.
 * 2. Optionally extracts up to 3 explicit, durable user facts/preferences into
 *    Souvenirs v2 through `MemoryWriteService::save()` (inheriting 3-tier
 *    deduplication, quotas, and billing) ONLY when every guard is green.
 */
final class ConversationConsolidationService
{
    private const DEFAULT_MODEL = 'openrouter/openai/gpt-6-luna';
    private const MIN_BRANCH_MESSAGES = 4;
    private const MAX_TRANSCRIPT_CHARS = 60000;
    private const MAX_EXTRACTED_MEMORIES = 3;

    private const SUMMARY_PROMPT = <<<'PROMPT'
You summarize completed conversations for Avatawork's episodic search index.
Respond ONLY with valid JSON matching this schema:
{
  "summary": "Concise 2-5 sentence summary in the conversation language (topics, decisions, deliverables).",
  "keywords": "comma-separated list of 5-12 salient keywords, project names, client names, and topics"
}
Do not include any text outside the JSON object.
PROMPT;

    private const MEMORY_EXTRACTION_PROMPT = <<<'PROMPT'
Extract AT MOST 3 durable personal facts, standing response preferences, or explicit ongoing
project states that the USER directly stated in this conversation and that will remain
useful in FUTURE conversations.
Strict rules:
- Extract ONLY facts explicitly stated by the USER (never speculate or infer from assistant replies).
- Ignore one-off tasks, greetings, or transient chat details.
- Output ONLY a valid JSON array of objects with keys:
  content (single sentence), kind ("preference"|"fact"|"project_state"|"reference"), valid_until_days (int|null).
- If nothing deserves long-term memory, output exactly [].
PROMPT;

    private ApprovedKnowledgeModelPolicy $knowledgeModels;
    private ConversationBranchWalker $walker;

    public function __construct(
        private AiServiceFactoryInterface $factory,
        private ConversationSummaryRepositoryInterface $summaries,
        private ?MemoryWriteService $memoryWriter = null,
        private ?MemoryQuotaService $memoryQuota = null,
        ?ApprovedKnowledgeModelPolicy $knowledgeModels = null,
        ?ConversationBranchWalker $walker = null,
        private ?LoggerInterface $logger = null,
        #[Inject('option.features.compaction.model')]
        private ?string $configuredModel = null,
        #[Inject('option.features.titler.model')]
        private ?string $titlerModel = null,
        #[Inject('option.features.tools.memory.is_enabled')]
        private ?bool $memoryFeatureEnabled = null,
        #[Inject('option.features.tools.memory.async_consolidation_enabled')]
        private bool $asyncConsolidationEnabled = false,
    ) {
        $this->knowledgeModels = $knowledgeModels ?? new ApprovedKnowledgeModelPolicy();
        $this->walker = $walker ?? new ConversationBranchWalker();
    }

    public function consolidate(ConversationEntity $conversation): ?ConversationSummaryEntity
    {
        // Temporary / private-mode conversations leave zero trace.
        if ($conversation->isTemporary()) {
            return null;
        }

        $leaf = $conversation->getLastMessage();
        if ($leaf === null) {
            return null;
        }

        $existing = $this->summaries->findByConversationId($conversation->getId());
        if (
            $existing !== null
            && $existing->getLastMessageId()->toString() === $leaf->getId()->getValue()->toString()
        ) {
            return $existing;
        }

        $walk = $this->walker->walk($leaf, $conversation->getCompactionSnapshots());
        $totalSignals = count($walk->messagesAfterCheckpoint)
            + ($walk->checkpoint?->compactedMessageCount ?? 0);
        if ($totalSignals < self::MIN_BRANCH_MESSAGES) {
            return null;
        }

        $usesKnowledge = $this->conversationUsesKnowledge($conversation);
        $model = $this->resolveModel(
            $usesKnowledge || $conversation->getMeta(ApprovedKnowledgeModelPolicy::DOCUMENTS_READ_META) === true,
            $leaf->getModel(),
        );
        if ($model === null) {
            return null;
        }

        $transcript = $this->renderTranscript($walk->checkpoint?->summaryText, $walk->messagesAfterCheckpoint);
        if ($transcript === '') {
            return null;
        }

        /** @var TextCompletionServiceInterface $service */
        $service = $this->factory->create(TextCompletionServiceInterface::class, $model);
        $resp = $service->complete($model, self::SUMMARY_PROMPT, $transcript, 600);
        $parsed = $this->parseJsonObject($resp->text);
        if ($parsed === null || trim((string) ($parsed['summary'] ?? '')) === '') {
            return null;
        }

        $summaryText = trim((string) $parsed['summary']);
        $keywords = is_string($parsed['keywords'] ?? null) ? trim($parsed['keywords']) : null;

        if ($existing !== null) {
            $existing->refresh($leaf->getId()->getValue(), $summaryText, $keywords);
            $summary = $existing;
        } else {
            $summary = new ConversationSummaryEntity(
                $conversation,
                $leaf->getId()->getValue(),
                $summaryText,
                $keywords,
            );
        }

        if (!$usesKnowledge && $this->shouldExtractMemories($conversation)) {
            $this->extractMemories($conversation, $service, $model, $transcript);
            $summary->markMemoryConsolidated();
        }

        $this->summaries->save($summary);

        return $summary;
    }

    private function shouldExtractMemories(ConversationEntity $conversation): bool
    {
        if (
            !$this->asyncConsolidationEnabled
            || !$this->memoryFeatureEnabled
            || $this->memoryWriter === null
            || $this->memoryQuota === null
        ) {
            return false;
        }

        $workspace = $conversation->getWorkspace();
        $user = $conversation->getUser();

        if (!$this->memoryQuota->isAutoSaveEnabled($workspace)) {
            return false;
        }

        if ($user->getPreferences()->memories === false) {
            return false;
        }

        return !$this->memoryQuota->usageFor($user, $workspace)->isFull();
    }

    private function extractMemories(
        ConversationEntity $conversation,
        TextCompletionServiceInterface $service,
        Model $model,
        string $transcript,
    ): void {
        try {
            $resp = $service->complete($model, self::MEMORY_EXTRACTION_PROMPT, $transcript, 500);
            $items = $this->parseJsonList($resp->text);
            if ($items === []) {
                return;
            }

            $saved = 0;
            foreach ($items as $entry) {
                if ($saved >= self::MAX_EXTRACTED_MEMORIES) {
                    break;
                }
                if (!is_array($entry) || !is_string($entry['content'] ?? null)) {
                    continue;
                }
                $content = trim($entry['content']);
                if ($content === '' || mb_strlen($content) > 500) {
                    continue;
                }

                $kind = MemoryKind::fromInput($entry['kind'] ?? null);
                $validUntil = null;
                if (is_int($entry['valid_until_days'] ?? null) && $entry['valid_until_days'] > 0) {
                    $days = min(365, $entry['valid_until_days']);
                    $validUntil = (new DateTimeImmutable())->modify('+' . $days . ' days');
                }

                $this->memoryWriter?->save(
                    $conversation->getUser(),
                    $conversation->getWorkspace(),
                    $content,
                    [],
                    $kind,
                    $validUntil,
                );
                $saved++;
            }
        } catch (Throwable $error) {
            $this->logger?->warning('Async conversation memory extraction failed.', [
                'conversation_id' => (string) $conversation->getId(),
                'exception' => $error,
            ]);
        }
    }

    private function resolveModel(bool $usesKnowledge, Model $fallbackModel): ?Model
    {
        $configured = trim((string) ($this->configuredModel ?: $this->titlerModel ?: self::DEFAULT_MODEL));
        $candidate = new Model($configured !== '' ? $configured : self::DEFAULT_MODEL);

        if (!$usesKnowledge) {
            return $candidate;
        }

        if ($this->knowledgeModels->allows($candidate)) {
            return $candidate;
        }

        if ($fallbackModel->value && $this->knowledgeModels->allows($fallbackModel)) {
            return $fallbackModel;
        }

        return null;
    }

    private function conversationUsesKnowledge(ConversationEntity $conversation): bool
    {
        if ($conversation->getMeta('ax_brain_knowledge_used') === true) {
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
    private function renderTranscript(?string $checkpointSummary, array $messages): string
    {
        $blocks = [];
        if ($checkpointSummary !== null && trim($checkpointSummary) !== '') {
            $blocks[] = "Earlier summary:\n" . trim($checkpointSummary);
        }

        $total = count($messages);
        foreach ($messages as $i => $message) {
            $text = trim((string) ($message->getText() ?? ''));
            if ($text === '') {
                continue;
            }
            $role = strtoupper($message->getRole()->value);
            $blocks[] = $role . ': ' . mb_substr($text, 0, 2000);
            if ($total - $i <= 0) {
                break;
            }
        }

        $joined = implode("\n\n", $blocks);
        if (mb_strlen($joined) > self::MAX_TRANSCRIPT_CHARS) {
            $joined = mb_substr($joined, -self::MAX_TRANSCRIPT_CHARS);
        }

        return trim($joined);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseJsonObject(string $raw): ?array
    {
        $clean = trim($raw);
        if (preg_match('/\{.*\}/s', $clean, $m)) {
            $clean = $m[0];
        }

        $decoded = json_decode($clean, true);

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
    }

    /**
     * @return list<mixed>
     */
    private function parseJsonList(string $raw): array
    {
        $clean = trim($raw);
        if (preg_match('/\[.*\]/s', $clean, $m)) {
            $clean = $m[0];
        }

        $decoded = json_decode($clean, true);

        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }
}
