<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\SortParameter;
use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Throwable;

class ConversationLearningSourceCollector
{
    public function __construct(
        private LibraryItemRepositoryInterface $library
    ) {
    }

    /**
     * @return array<ActivityLearningSourceEntity>
     */
    public function collect(
        LearningGoalEntity $goal,
        ?DateTimeInterface $start = null,
        ?DateTimeInterface $end = null,
        int $limit = 10
    ): array {
        if (!$goal->allowsSourceType(ActivityLearningSourceType::AI_CONVERSATION)) {
            return [];
        }

        $items = $this->library
            ->filterByWorkspace($goal->getWorkspace())
            ->filterByUser($goal->getUser(), $goal->getWorkspace())
            ->filterByType(ItemType::CONVERSATION)
            ->excludeTemporary();

        if ($start) {
            $items = $items->createdAfter($start);
        }

        if ($end) {
            $items = $items->createdBefore($end);
        }

        $items = $items
            ->sort(SortDirection::DESC, SortParameter::CREATED_AT)
            ->setMaxResults(new MaxResults(max(1, $limit)));

        $sources = [];
        foreach ($items as $item) {
            if (!$item instanceof ConversationEntity) {
                continue;
            }

            $text = $this->conversationText($item);
            if ($text === '') {
                continue;
            }

            $source = new ActivityLearningSourceEntity(
                $goal->getWorkspace(),
                $goal->getUser(),
                ActivityLearningSourceType::AI_CONVERSATION,
                $text,
                (string) $item->getId()
            );
            $source
                ->setSourceTitle((string) ($item->getTitle()->value ?? 'Conversation IA'))
                ->setMetadata([
                    'conversation_id' => (string) $item->getId(),
                ]);

            $sources[] = $source;
        }

        return $sources;
    }

    private function conversationText(ConversationEntity $conversation): string
    {
        $lines = [];

        try {
            foreach ($conversation->getMessages(0, 8) as $message) {
                $content = trim((string) $message->getContent()->value);

                if ($content === '') {
                    continue;
                }

                $lines[] = $message->getRole()->value . ': ' . preg_replace('/\s+/', ' ', $content);
            }
        } catch (Throwable) {
            return '';
        }

        return trim(implode("\n", $lines));
    }
}
