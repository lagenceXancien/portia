<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Visibility;
use DateTimeInterface;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

class WorkFolderContextBlockExtractor
{
    private const CHUNK_SIZE = 1200;
    private const CHUNK_OVERLAP = 160;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderItemRepositoryInterface $items,
        private WorkFolderLinkRepositoryInterface $links,
        private WorkFolderContactRepositoryInterface $contacts,
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $libraryItems
    ) {
    }

    /**
     * @return array<int,WorkFolderContextBlockData>
     */
    public function extract(WorkFolderEntity $folder): array
    {
        $blocks = [];
        $clientFolder = $this->clientFolderFor($folder);

        $blocks[] = $this->folderBlock($folder, 'folder_profile', 1.0);

        if ($folder->getParent()) {
            $blocks[] = $this->folderBlock($folder->getParent(), 'parent_folder_profile', 0.95, $folder);
        }

        // Deeper than a project: the client's profile still frames the work.
        if (
            $clientFolder !== null
            && $clientFolder !== $folder
            && $clientFolder !== $folder->getParent()
        ) {
            $blocks[] = $this->folderBlock($clientFolder, 'parent_folder_profile', 0.9, $folder);
        }

        foreach ($this->folders->filterByParent($folder) as $child) {
            if ($child instanceof WorkFolderEntity) {
                $blocks[] = $this->folderBlock($child, 'child_folder', 0.58, $folder);
            }
        }

        if ($folder->getType() === WorkFolderType::PROJECT) {
            foreach ($this->items->filterByFolder($folder)->recentFirst() as $item) {
                if ($item instanceof WorkFolderItemEntity) {
                    array_push($blocks, ...$this->itemBlocks($folder, $item, 'folder_item', 0.68));
                }
            }
        }

        foreach ($this->links->filterByFolder($folder)->filterFolderLevel()->recentFirst() as $link) {
            if ($link instanceof WorkFolderLinkEntity) {
                array_push($blocks, ...$this->linkBlocks($folder, $link, 'folder_link', 0.72));
            }
        }

        if ($folder->getType() === WorkFolderType::PROJECT) {
            foreach ($this->links->filterByFolder($folder)->filterTaskLevel()->recentFirst() as $link) {
                if ($link instanceof WorkFolderLinkEntity) {
                    array_push($blocks, ...$this->linkBlocks($folder, $link, 'task_attached_link', 0.78));
                }
            }
        }

        if ($folder->getType() === WorkFolderType::PROJECT) {
            foreach ($this->tasks->filterByFolder($folder)->open()->manualOrder() as $task) {
                if ($task instanceof WorkFolderTaskEntity) {
                    array_push($blocks, ...$this->taskBlocks($folder, $task));
                }
            }
        }

        if ($clientFolder) {
            foreach ($this->contacts->filterByFolder($clientFolder)->recentFirst() as $contact) {
                if ($contact instanceof WorkFolderContactEntity) {
                    $blocks[] = $this->contactBlock($folder, $clientFolder, $contact);
                }
            }

            if (!$clientFolder->getId()->equals($folder->getId())) {
                foreach ($this->links->filterByFolder($clientFolder)->filterFolderLevel()->recentFirst() as $link) {
                    if ($link instanceof WorkFolderLinkEntity) {
                        array_push($blocks, ...$this->linkBlocks($folder, $link, 'client_folder_link', 0.76));
                    }
                }
            }
        }

        return array_values(array_filter(
            $blocks,
            static fn(WorkFolderContextBlockData $block): bool => trim($block->content) !== ''
        ));
    }

    private function clientFolderFor(WorkFolderEntity $folder): ?WorkFolderEntity
    {
        return $folder->getRootClient();
    }

    private function folderBlock(
        WorkFolderEntity $source,
        string $type,
        float $importance,
        ?WorkFolderEntity $scope = null
    ): WorkFolderContextBlockData {
        $scope ??= $source;

        return new WorkFolderContextBlockData(
            $type,
            (string) $source->getId(),
            $this->sourceKey($scope, $type, (string) $source->getId()),
            $source->getName(),
            implode("\n", array_filter([
                'Dossier: ' . $source->getName(),
                'Type: ' . $source->getType()->value,
                'Statut: ' . $source->getStatus()->value,
                $source->getSummary() ? 'Résumé: ' . $source->getSummary() : null,
                $source->getClientIndustry() ? 'Secteur: ' . $source->getClientIndustry() : null,
                $source->getClientWebsite() ? 'Site web: ' . $source->getClientWebsite() : null,
                $source->getClientPrimaryNeed() ? 'Besoin principal: ' . $source->getClientPrimaryNeed() : null,
            ])),
            [
                'folder_id' => (string) $source->getId(),
                'scope_folder_id' => (string) $scope->getId(),
                'type' => $source->getType()->value,
            ],
            $importance,
            $source->getUpdatedAt() ?? $source->getCreatedAt()
        );
    }

    /**
     * @return array<int,WorkFolderContextBlockData>
     */
    private function itemBlocks(
        WorkFolderEntity $scope,
        WorkFolderItemEntity $item,
        string $type,
        float $importance
    ): array {
        $content = implode("\n", array_filter([
            'Mémoire projet: ' . $item->getTitle(),
            'Type: ' . $item->getType()->value,
            $item->isDone() ? 'Terminé: oui' : null,
            $item->getDueAt() ? 'Échéance: ' . $item->getDueAt()->format('Y-m-d') : null,
            $item->getBody(),
        ]));

        return $this->chunkedBlocks(
            $scope,
            $type,
            (string) $item->getId(),
            $item->getTitle(),
            $content,
            [
                'item_id' => (string) $item->getId(),
                'item_type' => $item->getType()->value,
                'folder_id' => (string) $item->getFolder()->getId(),
            ],
            $importance,
            $item->getUpdatedAt() ?? $item->getCreatedAt()
        );
    }

    private function contactBlock(
        WorkFolderEntity $scope,
        WorkFolderEntity $clientFolder,
        WorkFolderContactEntity $contact
    ): WorkFolderContextBlockData {
        return new WorkFolderContextBlockData(
            'client_contact',
            (string) $contact->getId(),
            $this->sourceKey($scope, 'client_contact', (string) $contact->getId()),
            $contact->getName(),
            implode("\n", array_filter([
                'Contact client: ' . $contact->getName(),
                $contact->getRole() ? 'Rôle: ' . $contact->getRole() : null,
                $contact->getEmail() ? 'Email: ' . $contact->getEmail() : null,
                $contact->getPhone() ? 'Téléphone: ' . $contact->getPhone() : null,
                $contact->isPrimary() ? 'Contact principal: oui' : null,
                $contact->getNotes() ? 'Notes: ' . $contact->getNotes() : null,
            ])),
            [
                'contact_id' => (string) $contact->getId(),
                'client_folder_id' => (string) $clientFolder->getId(),
                'is_primary' => $contact->isPrimary(),
            ],
            $contact->isPrimary() ? 0.92 : 0.7,
            $contact->getUpdatedAt() ?? $contact->getCreatedAt()
        );
    }

    /**
     * @return array<int,WorkFolderContextBlockData>
     */
    private function taskBlocks(WorkFolderEntity $scope, WorkFolderTaskEntity $task): array
    {
        $blocks = [];
        $document = $task->getDocument();
        $documentIsShared = !$document->hasMeta('coach_runtime')
            && $document->getVisibility() !== Visibility::PRIVATE
            && $document->getWorkspace()->getId()->equals($scope->getWorkspace()->getId());

        $blocks[] = new WorkFolderContextBlockData(
            'project_task',
            (string) $task->getId(),
            $this->sourceKey($scope, 'project_task', (string) $task->getId()),
            $task->getTitle(),
            implode("\n", array_filter([
                'Tâche projet: ' . $task->getTitle(),
                'Statut: ' . $task->getStatus()->value,
                'Priorité: ' . $task->getPriority()->value,
                $task->getDescription() ? 'Description: ' . $task->getDescription() : null,
                $task->getDueAt() ? 'Échéance: ' . $task->getDueAt()->format('Y-m-d') : null,
                $documentIsShared ? 'Document éditeur: ' . $document->getTitle()->value : null,
            ])),
            [
                'task_id' => (string) $task->getId(),
                'document_id' => $documentIsShared ? (string) $document->getId() : null,
                'status' => $task->getStatus()->value,
                'priority' => $task->getPriority()->value,
            ],
            0.9,
            $task->getUpdatedAt() ?? $task->getCreatedAt()
        );

        if ($documentIsShared) {
            array_push($blocks, ...$this->chunkedBlocks(
                $scope,
                'task_editor_document',
                (string) $document->getId(),
                (string) $document->getTitle()->value,
                (string) $document->getContent()->value,
                [
                    'task_id' => (string) $task->getId(),
                    'document_id' => (string) $document->getId(),
                    'document_title' => (string) $document->getTitle()->value,
                ],
                0.82,
                $document->getUpdatedAt() ?? $document->getCreatedAt()
            ));
        }

        return $blocks;
    }

    /**
     * @return array<int,WorkFolderContextBlockData>
     */
    private function linkBlocks(
        WorkFolderEntity $scope,
        WorkFolderLinkEntity $link,
        string $type,
        float $importance
    ): array {
        $isLibraryLink = in_array(
            $link->getType(),
            [WorkFolderLinkType::LIBRARY_ITEM, WorkFolderLinkType::CONVERSATION],
            true
        );
        $item = $isLibraryLink ? $this->linkedLibraryItem($link) : null;
        if ($isLibraryLink && $item === null) {
            return [];
        }

        $title = $link->getTitle() ?: $link->getType()->value;
        $task = $link->getTask();
        $content = implode("\n", array_filter([
            'Objet Avatawork lié: ' . $title,
            'Type: ' . $link->getType()->value,
            'Resource ID: ' . (string) $link->getResourceId(),
            $task ? 'Attached to task: ' . $task->getTitle() : null,
            $task ? 'Task status: ' . $task->getStatus()->value : null,
        ]));

        $blocks = [new WorkFolderContextBlockData(
            $type,
            (string) $link->getId(),
            $this->sourceKey($scope, $type, (string) $link->getId()),
            $title,
            $content,
            [
                'link_id' => (string) $link->getId(),
                'link_type' => $link->getType()->value,
                'resource_id' => (string) $link->getResourceId(),
                'linked_folder_id' => (string) $link->getFolder()->getId(),
                'task_id' => $link->getTask() ? (string) $link->getTask()->getId() : null,
            ],
            $importance,
            $link->getUpdatedAt() ?? $link->getCreatedAt()
        )];

        if ($item) {
            array_push($blocks, ...$this->chunkedBlocks(
                $scope,
                'linked_' . $link->getType()->value,
                (string) $item->getId(),
                (string) $item->getTitle()->value,
                $this->libraryItemText($item),
                [
                    'link_id' => (string) $link->getId(),
                    'resource_id' => (string) $item->getId(),
                    'resource_type' => $link->getType()->value,
                    'task_id' => $task ? (string) $task->getId() : null,
                ],
                $importance + 0.05,
                $item->getUpdatedAt() ?? $item->getCreatedAt()
            ));
        }

        return $blocks;
    }

    private function linkedLibraryItem(WorkFolderLinkEntity $link): ?AbstractLibraryItemEntity
    {
        if (!in_array($link->getType(), [WorkFolderLinkType::LIBRARY_ITEM, WorkFolderLinkType::CONVERSATION], true)) {
            return null;
        }

        try {
            $item = $this->libraryItems->ofId($link->getResourceId());
        } catch (LibraryItemNotFoundException) {
            return null;
        }

        return !$item->hasMeta('coach_runtime')
            && $item->getWorkspace()->getId()->equals(
                $link->getFolder()->getWorkspace()->getId()
            )
            && $item->getVisibility() !== Visibility::PRIVATE
            ? $item
            : null;
    }

    private function libraryItemText(AbstractLibraryItemEntity $item): string
    {
        if ($item instanceof DocumentEntity) {
            return (string) $item->getContent()->value;
        }

        if (!$item instanceof ConversationEntity) {
            return '';
        }

        $lines = [];
        foreach ($item->getMessages() as $message) {
            $content = trim((string) $message->getContent()->value);
            if ($content !== '') {
                $lines[] = $message->getRole()->value . ': ' . $content;
            }
        }

        return implode("\n\n", $lines);
    }

    /**
     * @param array<string,mixed> $metadata
     * @return array<int,WorkFolderContextBlockData>
     */
    private function chunkedBlocks(
        WorkFolderEntity $scope,
        string $type,
        string $sourceId,
        string $title,
        string $content,
        array $metadata,
        float $importance,
        ?DateTimeInterface $updatedAt
    ): array {
        $chunks = $this->chunks($content);
        $blocks = [];

        foreach ($chunks as $index => $chunk) {
            $blocks[] = new WorkFolderContextBlockData(
                $type,
                $sourceId,
                $this->sourceKey($scope, $type, $sourceId, $index),
                $index === 0 ? $title : sprintf('%s (%d)', $title, $index + 1),
                $chunk,
                $metadata + [
                    'chunk_index' => $index,
                    'chunk_count' => count($chunks),
                ],
                $importance,
                $updatedAt
            );
        }

        return $blocks;
    }

    /**
     * @return array<int,string>
     */
    private function chunks(string $text): array
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($text === '') {
            return [];
        }

        if (mb_strlen($text) <= self::CHUNK_SIZE) {
            return [$text];
        }

        $chunks = [];
        $offset = 0;
        $length = mb_strlen($text);

        while ($offset < $length) {
            $chunk = trim(mb_substr($text, $offset, self::CHUNK_SIZE));
            if ($chunk !== '') {
                $chunks[] = $chunk;
            }

            $offset += self::CHUNK_SIZE - self::CHUNK_OVERLAP;
        }

        return $chunks;
    }

    private function sourceKey(
        WorkFolderEntity $scope,
        string $type,
        string $sourceId,
        int $chunk = 0
    ): string {
        $key = implode(':', [
            (string) $scope->getId(),
            $type,
            $sourceId,
            (string) $chunk,
        ]);

        return mb_strlen($key) <= 240
            ? $key
            : (string) $scope->getId() . ':' . $type . ':' . hash('sha256', $key);
    }
}
