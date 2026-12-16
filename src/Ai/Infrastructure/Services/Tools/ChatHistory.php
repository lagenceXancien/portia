<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Repositories\ConversationSummaryRepositoryInterface;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\SortParameter;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ChatHistory extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'chat_history';

    public function __construct(
        private LibraryItemRepositoryInterface $repo,
        #[Inject('option.features.tools.chat_history.is_enabled')]
        private ?bool $isEnabled = null,
        // A missing dedicated setting inherits the historical memory switch.
        #[Inject('option.features.tools.memory.is_enabled')]
        private ?bool $legacyIsEnabled = null,
        private ?ConversationSummaryRepositoryInterface $summaries = null,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) ($this->isEnabled ?? $this->legacyIsEnabled);
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Searches or retrieves past chat conversations from the workspace, using episodic summaries when available. Pass "query" to find discussions about a specific topic, project, or decision across past months.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        return 'Use the ' . self::LOOKUP_KEY . ' tool when: 1) the user explicitly references previous conversations (e.g., "what did we discuss", "remember when"), 2) you need additional context from past discussions to answer the current question, or 3) when other information sources don\'t contain the answer and past conversations might help. Pass a "query" whenever looking for a specific subject.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "query" => [
                    "type" => "string",
                    "description" => "Optional keywords or topic to search across past conversations and their episodic summaries."
                ],
                "limit" => [
                    "type" => "integer",
                    "description" => "The number of conversations to retrieve. Minimum 1, maximum 50. Defaults to 10 if not specified."
                ]
            ],
            "required" => []
        ];
    }

    /**
     * Intelligently truncates text to complete sentences within character limits
     */
    private function truncateToCompleteSentence(
        string $text,
        int $targetLength = 100,
        int $maxLength = 500
    ): string {
        // If text is already within target length, return as is
        if (mb_strlen($text) <= $targetLength) {
            return $text;
        }

        // If text is longer than max length, truncate to max length first
        if (mb_strlen($text) > $maxLength) {
            $text = mb_substr($text, 0, $maxLength);
        }

        // Find sentence endings (., !, ?, :, ;) followed by whitespace or end of string
        $sentenceEndings = ['.', '!', '?', ':', ';'];
        $bestCutoff = $targetLength;
        $bestLength = 0;
        $closestToTarget = $targetLength;
        $closestDistance = PHP_INT_MAX;

        // Look for sentence endings within the entire range (0 to maxLength)
        for ($i = 1; $i <= mb_strlen($text); $i++) {
            $char = mb_substr($text, $i - 1, 1);

            if (in_array($char, $sentenceEndings)) {
                // Check if next character is whitespace or end of string
                $nextChar = mb_substr($text, $i, 1);
                if ($i >= mb_strlen($text) || preg_match('/\s/', $nextChar)) {
                    $distance = abs($i - $targetLength);

                    // If this sentence ending is within the target range, prefer it
                    if ($i >= $targetLength && $i <= $maxLength) {
                        $bestCutoff = $i;
                        $bestLength = $i;
                        break; // Found a good one, stop searching
                    }

                    // Keep track of the closest sentence ending to target
                    if ($distance < $closestDistance) {
                        $closestDistance = $distance;
                        $closestToTarget = $i;
                    }
                }
            }
        }

        // If we found a sentence ending within the target range, use it
        if ($bestLength > 0) {
            return mb_substr($text, 0, $bestCutoff);
        }

        // If no sentence ending in target range, use the closest one if it's reasonable
        if ($closestToTarget > 0 && $closestToTarget <= $maxLength) {
            return mb_substr($text, 0, $closestToTarget);
        }

        // If still no good sentence ending found, try to find word boundaries
        for ($i = $targetLength; $i <= mb_strlen($text); $i++) {
            $char = mb_substr($text, $i - 1, 1);
            if (preg_match('/\s/', $char)) {
                return mb_substr($text, 0, $i - 1); // Cut before the space
            }
        }

        // Last resort: use the target length
        return mb_substr($text, 0, $targetLength);
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $limit = $this->boundedLimit($params['limit'] ?? 10);
        $query = trim((string) ($params['query'] ?? ''));

        if ($query !== '' && $this->summaries !== null) {
            $matched = $this->summaries->searchForUser($user, $workspace, $query, $limit);
            if ($matched !== []) {
                $conversations = [];
                foreach ($matched as $summary) {
                    $convId = $summary->getConversationId()->toString();
                    $title = null;
                    $owner = [
                        'id' => (string) $user->getId()->getValue(),
                        'first_name' => $user->getFirstName(),
                        'last_name' => $user->getLastName(),
                    ];

                    try {
                        $entity = $this->repo->ofId(new Id($convId));
                        if (!$entity instanceof ConversationEntity || $entity->isTemporary()) {
                            continue;
                        }
                        $title = $entity->getTitle()->value;
                        $owner = [
                            'id' => $entity->getUser()->getId()->getValue()->toString(),
                            'first_name' => $entity->getUser()->getFirstName(),
                            'last_name' => $entity->getUser()->getLastName(),
                        ];
                    } catch (\Throwable) {
                        continue;
                    }

                    $conversations[] = [
                        'id' => $convId,
                        'title' => $title,
                        'episodic_summary' => $summary->getSummaryText(),
                        'keywords' => $summary->getKeywords(),
                        'updated_at' => $summary->getUpdatedAt()->getTimestamp(),
                        'owner' => $owner,
                    ];
                }

                if ($conversations !== []) {
                    $content = "Relevant past conversations matching the query are listed below. <chat_history>: "
                        . json_encode($conversations, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                        . "</chat_history>";

                    return new CallResponse($content, new CreditCount(0));
                }
            }
        }

        $entities = iterator_to_array(
            $this->repo->filterByUser($user, $workspace)
                ->filterByType(ItemType::CONVERSATION)
                // Private chats are nobody's history, this chat's included.
                ->excludeTemporary()
                ->sort(SortDirection::DESC, SortParameter::UPDATED_AT)
                ->setMaxResults(new MaxResults($limit)),
            false,
        );

        $summaryMap = [];
        if ($this->summaries !== null && $entities !== []) {
            $ids = array_values(array_map(
                static fn($e): Id => $e->getId(),
                array_filter($entities, static fn($e): bool => $e instanceof ConversationEntity),
            ));
            $summaryMap = $this->summaries->findByConversationIds($ids);
        }

        $conversations = [];
        /** @var ConversationEntity $entity */
        foreach ($entities as $entity) {
            $convId = $entity->getId()->getValue()->toString();
            $summary = $summaryMap[$convId] ?? null;

            $entry = [
                'id' => $convId,
                'title' => $entity->getTitle()->value,
                'created_at' => ($entity->getUpdatedAt() ?? $entity->getCreatedAt())->getTimestamp(),
                'owner' => [
                    'id' => $entity->getUser()->getId()->getValue()->toString(),
                    'first_name' => $entity->getUser()->getFirstName(),
                    'last_name' => $entity->getUser()->getLastName(),
                ],
            ];

            if ($summary !== null) {
                $entry['episodic_summary'] = $summary->getSummaryText();
                $entry['keywords'] = $summary->getKeywords();
            } else {
                $messages = [];
                foreach ($entity->getMessages(-10) as $m) {
                    $message = [
                        'id' => $m->getId()->getValue()->toString(),
                        'role' => $m->getRole()->name,
                        'content' => $this->truncateToCompleteSentence($m->getText() ?? '', 100, 500),
                        'created_at' => $m->getCreatedAt()->getTimestamp(),
                        'owner' => null,
                    ];

                    $owner = $m->getUser();
                    if ($owner) {
                        $message['owner'] = [
                            'id' => $owner->getId()->getValue()->toString(),
                            'first_name' => $owner->getFirstName(),
                            'last_name' => $owner->getLastName(),
                        ];
                    }

                    $messages[] = $message;
                }
                $entry['messages'] = $messages;
            }

            $conversations[] = $entry;
        }

        $content = "Workspace recent chats are listed below. Pick the most relevant chat to answer the user's question. <chat_history>: " . json_encode($conversations, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "</chat_history>";

        return new CallResponse(
            $content,
            new CreditCount(0)
        );
    }

    private function boundedLimit(mixed $value): int
    {
        if (
            !is_int($value)
            && !(is_string($value) && preg_match('/^-?\d+$/', $value) === 1)
        ) {
            return 10;
        }

        return max(1, min(50, (int) $value));
    }
}
