<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\SortParameter;
use Ai\Domain\ValueObjects\State;
use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;

final class CoachDocumentLearningSourceCollector
{
    private const DOCUMENT_LIMIT = 12;
    private const DOCUMENT_TEXT_LIMIT = 1600;

    public function __construct(
        private LibraryItemRepositoryInterface $library,
        private EditorDocumentFormatter $formatter
    ) {
    }

    /**
     * @return list<ActivityLearningSourceEntity>
     */
    public function collect(
        LearningGoalEntity $goal,
        ?DateTimeInterface $start = null,
        ?DateTimeInterface $end = null,
        int $limit = self::DOCUMENT_LIMIT
    ): array {
        if (!$goal->allowsSourceType(ActivityLearningSourceType::DOCUMENT)) {
            return [];
        }

        $items = $this->library
            ->filterByWorkspace($goal->getWorkspace())
            ->filterByUser($goal->getUser(), $goal->getWorkspace())
            ->filterByType(ItemType::DOCUMENT)
            ->filterByState(State::COMPLETED, State::UNREAD);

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
            if (!$item instanceof DocumentEntity) {
                continue;
            }

            if (!$item->getWorkspace()->getId()->equals($goal->getWorkspace()->getId())
                || !$item->getUser()->getId()->equals($goal->getUser()->getId())
            ) {
                continue;
            }

            $text = $this->documentText($item);
            if ($text === '') {
                continue;
            }

            $source = new ActivityLearningSourceEntity(
                $goal->getWorkspace(),
                $goal->getUser(),
                ActivityLearningSourceType::DOCUMENT,
                $text,
                (string) $item->getId()
            );
            $source
                ->setSourceTitle((string) ($item->getTitle()->value ?? 'Document'))
                ->setMetadata([
                    'document_id' => (string) $item->getId(),
                    'source_kind' => 'library_document',
                ]);

            $sources[] = $source;
        }

        return $sources;
    }

    private function documentText(DocumentEntity $document): string
    {
        $text = trim((string) $document->getContent()->value);

        if ($text === '') {
            $text = trim($this->formatter->editorValueToMarkdown($document->getEditorValue()));
        }

        $text = preg_replace('/\s+/u', ' ', $text) ?: '';

        if (mb_strlen($text) > self::DOCUMENT_TEXT_LIMIT) {
            return mb_substr($text, 0, self::DOCUMENT_TEXT_LIMIT);
        }

        return $text;
    }
}
