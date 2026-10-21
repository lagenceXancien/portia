<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\LinkShareMode;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessResourceResolver;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Visibility;
use DateTimeInterface;
use Shared\Domain\ValueObjects\MaxResults;
use User\Domain\Entities\UserEntity;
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

class WorkFolderContextBuilder
{
    private const SNAPSHOT_LIMIT = 12;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderItemRepositoryInterface $items,
        private WorkFolderLinkRepositoryInterface $links,
        private WorkFolderContactRepositoryInterface $contacts,
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $libraryItems,
        private ?AccessDecisionService $access = null,
        private ?AccessResourceDescriptorFactory $descriptors = null,
        private ?AccessResourceResolver $resolver = null,
        private ?ResourceAccessGrantRepositoryInterface $grants = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function build(WorkFolderEntity $folder, ?UserEntity $viewer = null): array
    {
        if (!$this->canRead($folder, $viewer)) {
            return [];
        }
        $parent = $folder->getParent();
        if ($parent !== null && !$this->canRead($parent, $viewer)) {
            $parent = null;
        }
        // The client is the top of the branch, however deep the folder sits.
        $clientFolder = $folder->getRootClient();

        return [
            'folder' => $this->folderPayload($folder),
            'parent' => $parent ? $this->folderPayload($parent) : null,
            'parent_folder_context' => $clientFolder !== null
                && $clientFolder !== $folder
                && $this->canRead($clientFolder, $viewer)
                ? $this->folderKnowledgePayload($clientFolder, $viewer)
                : null,
            'children' => $this->childrenPayload($folder, $viewer),
            'items' => $folder->getType() === WorkFolderType::PROJECT
                ? $this->itemsPayload($folder)
                : ['count' => 0, 'items' => []],
            'links' => $this->linksPayload($folder, $viewer),
            'task_attached_objects' => $folder->getType() === WorkFolderType::PROJECT
                ? $this->taskAttachedObjectsPayload($folder, $viewer)
                : ['count' => 0, 'items' => []],
            'tasks' => $folder->getType() === WorkFolderType::PROJECT
                ? $this->tasksPayload($folder, $viewer)
                : ['count' => 0, 'items' => []],
            'client_context' => $this->clientContextPayload(
                $clientFolder !== null && $this->canRead($clientFolder, $viewer) ? $clientFolder : null
            ),
            'signals' => $this->signals($folder, $clientFolder !== null),
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function relevantBlocks(WorkFolderEntity $folder, ?UserEntity $viewer = null): array
    {
        $context = $this->build($folder, $viewer);
        if ($context === []) {
            return [];
        }
        $blocks = [];

        $blocks[] = [
            'id' => 'work_folder:' . (string) $folder->getId(),
            'type' => 'work_folder',
            'title' => $folder->getName(),
            'text' => implode("\n", array_filter([
                'Work folder: ' . $folder->getName(),
                'Type: ' . $folder->getType()->value,
                $folder->getSummary() ? 'Summary: ' . $folder->getSummary() : null,
            ])),
            'score' => 80,
        ];

        foreach ($context['children']['items'] ?? [] as $child) {
            $blocks[] = [
                'id' => 'work_folder_child:' . $child['id'],
                'type' => 'work_folder_child',
                'title' => $child['name'],
                'text' => implode("\n", array_filter([
                    'Child work folder: ' . $child['name'],
                    'Type: ' . $child['type'],
                    'Status: ' . $child['status'],
                    $child['summary'] ? 'Summary: ' . $child['summary'] : null,
                ])),
                'score' => $child['summary'] ? 58 : 50,
            ];
        }

        foreach ($context['items']['items'] ?? [] as $item) {
            $blocks[] = [
                'id' => 'work_folder_item:' . $item['id'],
                'type' => 'work_folder_item',
                'title' => $item['title'],
                'text' => implode("\n", array_filter([
                    'Folder item: ' . $item['title'],
                    'Type: ' . $item['type'],
                    $item['body'] ? 'Body: ' . $item['body'] : null,
                ])),
                'score' => $item['type'] === 'artifact' ? 62 : 40,
            ];
        }

        foreach ($context['links']['items'] ?? [] as $link) {
            $blocks[] = [
                'id' => 'work_folder_link:' . $link['id'],
                'type' => 'work_folder_link',
                'title' => $link['title'] ?: $link['type'],
                'text' => implode("\n", array_filter([
                    'Linked Avatawork object: ' . ($link['title'] ?: $link['type']),
                    'Type: ' . $link['type'],
                    'Resource ID: ' . $link['resource_id'],
                    $link['resource_title'] ? 'Resource title: ' . $link['resource_title'] : null,
                    $link['content_excerpt'] ? 'Content excerpt: ' . $link['content_excerpt'] : null,
                ])),
                'score' => $link['content_excerpt'] ? 52 : 28,
            ];
        }

        foreach ($context['task_attached_objects']['items'] ?? [] as $link) {
            $task = $link['task'] ?? null;
            $blocks[] = [
                'id' => 'work_folder_task_link:' . $link['id'],
                'type' => 'work_folder_task_link',
                'title' => $link['title'] ?: $link['type'],
                'text' => implode("\n", array_filter([
                    'Task-attached Avatawork object: ' . ($link['title'] ?: $link['type']),
                    'Type: ' . $link['type'],
                    'Resource ID: ' . $link['resource_id'],
                    is_array($task) ? 'Attached to task: ' . ($task['title'] ?? '') : null,
                    is_array($task) ? 'Task status: ' . ($task['status'] ?? '') : null,
                    $link['resource_title'] ? 'Resource title: ' . $link['resource_title'] : null,
                    $link['content_excerpt'] ? 'Content excerpt: ' . $link['content_excerpt'] : null,
                ])),
                'score' => $link['content_excerpt'] ? 66 : 44,
            ];
        }

        foreach ($context['tasks']['items'] ?? [] as $task) {
            $blocks[] = [
                'id' => 'work_folder_task:' . $task['id'],
                'type' => 'work_folder_task',
                'title' => $task['title'],
                'text' => implode("\n", array_filter([
                    'Project task: ' . $task['title'],
                    'Status: ' . $task['status'],
                    'Priority: ' . $task['priority'],
                    $task['description'] ? 'Description: ' . $task['description'] : null,
                    $task['due_at'] ? 'Due at: ' . $task['due_at'] : null,
                    $task['document_id'] ? 'Editor document ID: ' . $task['document_id'] : null,
                    $task['document_title'] ? 'Editor document title: ' . $task['document_title'] : null,
                    $task['document_excerpt'] ? 'Editor document excerpt: ' . $task['document_excerpt'] : null,
                ])),
                'score' => $task['document_excerpt'] ? 72 : 64,
            ];
        }

        foreach ($context['parent_folder_context']['links']['items'] ?? [] as $link) {
            $blocks[] = [
                'id' => 'parent_work_folder_link:' . $link['id'],
                'type' => 'parent_work_folder_link',
                'title' => $link['title'] ?: $link['type'],
                'text' => implode("\n", array_filter([
                    'Parent client linked Avatawork object: ' . ($link['title'] ?: $link['type']),
                    'Type: ' . $link['type'],
                    'Resource ID: ' . $link['resource_id'],
                    $link['resource_title'] ? 'Resource title: ' . $link['resource_title'] : null,
                    $link['content_excerpt'] ? 'Content excerpt: ' . $link['content_excerpt'] : null,
                ])),
                'score' => $link['content_excerpt'] ? 64 : 48,
            ];
        }

        if (($context['client_context']['company']['name'] ?? null)) {
            $company = $context['client_context']['company'];
            $blocks[] = [
                'id' => 'work_folder_client:' . ($company['id'] ?? 'client'),
                'type' => 'client_context',
                'title' => 'Parent client context',
                'text' => implode("\n", array_filter([
                    'Client: ' . ($company['name'] ?? ''),
                    ($company['industry'] ?? null) ? 'Industry: ' . $company['industry'] : null,
                    ($company['website'] ?? null) ? 'Website: ' . $company['website'] : null,
                    ($company['primary_need'] ?? null) ? 'Primary need: ' . $company['primary_need'] : null,
                    $company['summary'] ?? null,
                ])),
                'score' => 70,
            ];
        }

        foreach (($context['client_context']['contacts']['items'] ?? []) as $contact) {
            $name = trim((string) ($contact['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $blocks[] = [
                'id' => 'work_folder_client_contact:' . ($contact['id'] ?? md5($name)),
                'type' => 'client_contact',
                'title' => $name,
                'text' => implode("\n", array_filter([
                    'Client contact: ' . $name,
                    ($contact['role'] ?? null) ? 'Role: ' . $contact['role'] : null,
                    ($contact['email'] ?? null) ? 'Email: ' . $contact['email'] : null,
                    ($contact['phone'] ?? null) ? 'Phone: ' . $contact['phone'] : null,
                    ($contact['is_primary'] ?? false) ? 'Primary contact: yes' : null,
                    ($contact['notes'] ?? null) ? 'Notes: ' . $contact['notes'] : null,
                ])),
                'score' => ($contact['is_primary'] ?? false) ? 66 : 54,
            ];
        }

        foreach ($blocks as &$block) {
            $block['source_type'] = $block['type'];
            $block['source_id'] = $block['id'];
            $block['provenance'] = [
                'work_folder_id' => (string) $folder->getId(),
                'access_filter' => 'pre_retrieval',
            ];
        }
        unset($block);

        return $blocks;
    }

    /**
     * @return array<string,mixed>
     */
    private function folderPayload(WorkFolderEntity $folder): array
    {
        return [
            'id' => (string) $folder->getId(),
            'type' => $folder->getType()->value,
            'status' => $folder->getStatus()->value,
            'name' => $folder->getName(),
            'summary' => $folder->getSummary(),
            'client_website' => $folder->getClientWebsite(),
            'client_industry' => $folder->getClientIndustry(),
            'client_primary_need' => $folder->getClientPrimaryNeed(),
            'created_at' => $this->dateTime($folder->getCreatedAt()),
            'updated_at' => $this->dateTime($folder->getUpdatedAt()),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function childrenPayload(WorkFolderEntity $folder, ?UserEntity $viewer): array
    {
        $repo = $this->folders->filterByParent($folder);
        $items = [];

        foreach ($repo->setMaxResults(new MaxResults(self::SNAPSHOT_LIMIT)) as $child) {
            /** @var WorkFolderEntity $child */
            if (!$this->canRead($child, $viewer)) {
                continue;
            }
            $items[] = $this->folderPayload($child);
        }

        return [
            'count' => $repo->count(),
            'items' => $items,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function itemsPayload(WorkFolderEntity $folder): array
    {
        $repo = $this->items->filterByFolder($folder);
        $items = [];

        foreach ($repo->setMaxResults(new MaxResults(self::SNAPSHOT_LIMIT)) as $item) {
            /** @var WorkFolderItemEntity $item */
            $items[] = [
                'id' => (string) $item->getId(),
                'type' => $item->getType()->value,
                'title' => $item->getTitle(),
                'body' => $item->getBody(),
                'is_done' => $item->isDone(),
                'due_at' => $this->dateTime($item->getDueAt()),
                'created_at' => $this->dateTime($item->getCreatedAt()),
            ];
        }

        return [
            'count' => $repo->count(),
            'items' => $items,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function linksPayload(WorkFolderEntity $folder, ?UserEntity $viewer): array
    {
        $repo = $this->links->filterByFolder($folder)->filterFolderLevel();
        $items = [];

        foreach ($repo->setMaxResults(new MaxResults(self::SNAPSHOT_LIMIT)) as $link) {
            /** @var WorkFolderLinkEntity $link */
            $payload = $this->linkPayload($link, $viewer);
            if ($payload !== null) {
                $items[] = $payload;
            }
        }

        return [
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function taskAttachedObjectsPayload(WorkFolderEntity $folder, ?UserEntity $viewer): array
    {
        $repo = $this->links->filterByFolder($folder)->filterTaskLevel();
        $items = [];

        foreach ($repo->setMaxResults(new MaxResults(self::SNAPSHOT_LIMIT))->recentFirst() as $link) {
            /** @var WorkFolderLinkEntity $link */
            $task = $link->getTask();
            $payload = $this->linkPayload($link, $viewer);
            if ($payload === null) {
                continue;
            }

            $items[] = $payload + [
                'task' => $task ? $this->taskSummaryPayload($task, $viewer) : null,
            ];
        }

        return [
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function folderKnowledgePayload(WorkFolderEntity $folder, ?UserEntity $viewer = null): array
    {
        return [
            'folder' => $this->folderPayload($folder),
            'items' => ['count' => 0, 'items' => []],
            'links' => $this->linksPayload($folder, $viewer),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function taskLinksPayload(WorkFolderTaskEntity $task, ?UserEntity $viewer = null): array
    {
        $repo = $this->links->filterByFolder($task->getFolder())->filterByTask($task);
        $items = [];

        foreach ($repo->setMaxResults(new MaxResults(self::SNAPSHOT_LIMIT)) as $link) {
            /** @var WorkFolderLinkEntity $link */
            $payload = $this->linkPayload($link, $viewer);
            if ($payload !== null) {
                $items[] = $payload;
            }
        }

        return [
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function tasksPayload(WorkFolderEntity $folder, ?UserEntity $viewer): array
    {
        $repo = $this->tasks->filterByFolder($folder)->open();
        $items = [];

        foreach ($repo->setMaxResults(new MaxResults(self::SNAPSHOT_LIMIT))->manualOrder() as $task) {
            /** @var WorkFolderTaskEntity $task */
            $document = $task->getDocument();
            $documentIsShared = !$document->hasMeta('coach_runtime')
                && $this->canRead($document, $viewer)
                && $document->getWorkspace()->getId()->equals($folder->getWorkspace()->getId());

            $items[] = [
                'id' => (string) $task->getId(),
                'document_id' => $documentIsShared ? (string) $document->getId() : null,
                'document_title' => $documentIsShared ? $document->getTitle()->value : null,
                'document_excerpt' => $documentIsShared ? $this->excerpt($document->getContent()->value) : null,
                'title' => $task->getTitle(),
                'description' => $task->getDescription(),
                'status' => $task->getStatus()->value,
                'priority' => $task->getPriority()->value,
                'due_at' => $this->dateTime($task->getDueAt()),
                'remind_at' => $this->dateTime($task->getRemindAt()),
                'created_at' => $this->dateTime($task->getCreatedAt()),
            ];
        }

        return [
            'count' => $repo->count(),
            'items' => $items,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function taskSummaryPayload(WorkFolderTaskEntity $task, ?UserEntity $viewer): array
    {
        $document = $task->getDocument();
        $documentIsShared = !$document->hasMeta('coach_runtime')
            && $this->canRead($document, $viewer)
            && $document->getWorkspace()->getId()->equals($task->getFolder()->getWorkspace()->getId());

        return [
            'id' => (string) $task->getId(),
            'title' => $task->getTitle(),
            'status' => $task->getStatus()->value,
            'priority' => $task->getPriority()->value,
            'document_id' => $documentIsShared ? (string) $document->getId() : null,
            'document_title' => $documentIsShared ? $document->getTitle()->value : null,
        ];
    }

    /**
     * @return array<int,string>
     */
    private function signals(WorkFolderEntity $folder, bool $hasClientFolderContext): array
    {
        $signals = ['Work folder context is available'];

        if ($folder->getParent()) {
            $signals[] = sprintf(
                'This folder sits %d level(s) below the workspace root',
                count($folder->getAncestors())
            );
        }

        if ($hasClientFolderContext) {
            $signals[] = 'Client folder context is available for this folder';
        }

        return $signals;
    }

    /**
     * @return null|array<string,mixed>
     */
    private function clientContextPayload(?WorkFolderEntity $clientFolder): ?array
    {
        if (!$clientFolder || $clientFolder->getType() !== WorkFolderType::CLIENT) {
            return null;
        }

        $contactRepo = $this->contacts->filterByFolder($clientFolder);
        $contactItems = [];
        $primary = null;

        foreach ($contactRepo->setMaxResults(new MaxResults(self::SNAPSHOT_LIMIT))->recentFirst() as $contact) {
            /** @var WorkFolderContactEntity $contact */
            $payload = [
                'id' => (string) $contact->getId(),
                'name' => $contact->getName(),
                'email' => $contact->getEmail(),
                'phone' => $contact->getPhone(),
                'role' => $contact->getRole(),
                'is_primary' => $contact->isPrimary(),
                'notes' => $contact->getNotes(),
            ];

            $contactItems[] = $payload;

            if ($contact->isPrimary() && $primary === null) {
                $primary = $payload;
            }
        }

        return [
            'company' => [
                'id' => (string) $clientFolder->getId(),
                'name' => $clientFolder->getName(),
                'website' => $clientFolder->getClientWebsite(),
                'industry' => $clientFolder->getClientIndustry(),
                'summary' => $clientFolder->getSummary(),
                'primary_need' => $clientFolder->getClientPrimaryNeed(),
            ],
            'contacts' => [
                'count' => $contactRepo->count(),
                'primary' => $primary,
                'items' => $contactItems,
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function linkPayload(WorkFolderLinkEntity $link, ?UserEntity $viewer): ?array
    {
        if ($this->resolver !== null) {
            try {
                $target = $this->resolver->resolve($link->getType()->resourceType(), $link->getResourceId());
            } catch (\Throwable) {
                return null;
            }
            if (!$this->canRead($target, $viewer)) {
                return null;
            }
        } elseif (
            ($this->access !== null || $this->descriptors !== null || $this->grants !== null)
            && $link->getShareMode() === LinkShareMode::LOCKED
        ) {
            return null;
        }
        $payload = [
            'id' => (string) $link->getId(),
            'type' => $link->getType()->value,
            'resource_id' => (string) $link->getResourceId(),
            'title' => $link->getTitle(),
            'created_at' => $this->dateTime($link->getCreatedAt()),
        ];

        if (!in_array($link->getType(), [WorkFolderLinkType::LIBRARY_ITEM, WorkFolderLinkType::CONVERSATION], true)) {
            return $payload + [
                'resource_title' => null,
                'content_excerpt' => null,
            ];
        }

        $item = $this->linkedLibraryItem($link, $viewer);
        if ($item === null) {
            return null;
        }

        return $payload + [
            'resource_title' => $item->getTitle()->value,
            'content_excerpt' => $this->libraryItemExcerpt($item),
        ];
    }

    private function linkedLibraryItem(
        WorkFolderLinkEntity $link,
        ?UserEntity $viewer,
    ): ?AbstractLibraryItemEntity {
        try {
            $item = $this->libraryItems->ofId($link->getResourceId());
        } catch (LibraryItemNotFoundException) {
            return null;
        }

        if (
            $item->hasMeta('coach_runtime')
            || !$item->getWorkspace()->getId()->equals($link->getFolder()->getWorkspace()->getId())
            || !$this->canRead($item, $viewer)
        ) {
            return null;
        }

        return $item;
    }

    private function libraryItemExcerpt(AbstractLibraryItemEntity $item): ?string
    {
        if (!$item instanceof DocumentEntity) {
            if ($item instanceof ConversationEntity) {
                return $this->conversationExcerpt($item);
            }

            return null;
        }

        return $this->excerpt($item->getContent()->value);
    }

    private function conversationExcerpt(ConversationEntity $conversation): ?string
    {
        $lines = [];

        foreach ($conversation->getMessages(0, 8) as $message) {
            $content = trim((string) $message->getContent()->value);
            if ($content === '') {
                continue;
            }

            $lines[] = $message->getRole()->value . ': ' . $content;
        }

        return $this->excerpt(implode("\n", $lines));
    }

    private function excerpt(?string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text ?? ''));

        if ($text === '') {
            return null;
        }

        $limit = 1800;

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text) > $limit
                ? mb_substr($text, 0, $limit) . '...'
                : $text;
        }

        return strlen($text) > $limit
            ? substr($text, 0, $limit) . '...'
            : $text;
    }

    private function dateTime(?DateTimeInterface $dateTime): ?int
    {
        return $dateTime?->getTimestamp();
    }

    private function canRead(object $resource, ?UserEntity $viewer): bool
    {
        if ($viewer !== null && $this->access !== null) {
            return $this->access->isGranted(AccessCapability::READ, $viewer, $resource);
        }
        if ($viewer !== null) {
            return !$resource instanceof AbstractLibraryItemEntity
                || $resource->getVisibility() !== Visibility::PRIVATE
                || $resource->getUser()->getId()->equals($viewer->getId());
        }
        if ($this->descriptors === null || $this->grants === null) {
            // Compatibility for isolated callers which do not use the shared
            // access module. The production container injects these services
            // and therefore follows the fail-closed background policy below.
            $legacyCaller = $this->descriptors === null
                && $this->grants === null
                && $this->access === null;

            return $legacyCaller
                && (!$resource instanceof AbstractLibraryItemEntity
                    || $resource->getVisibility() !== Visibility::PRIVATE);
        }

        $descriptor = $this->descriptors->describe($resource);
        $workspace = $descriptor->workspace;
        if ($workspace === null) {
            return $descriptor->publication === \Access\Domain\ValueObjects\PublicationState::SYSTEM;
        }
        $folder = $descriptor->type === ResourceType::WORK_FOLDER
            ? $resource
            : $descriptor->folder;
        if ($this->hasWorkspaceGrant($descriptor->type, $descriptor->id, $workspace->getId())) {
            return true;
        }
        $seen = [];
        while ($folder instanceof WorkFolderEntity) {
            $id = (string) $folder->getId();
            if (isset($seen[$id])) {
                return false;
            }
            $seen[$id] = true;
            if ($this->hasWorkspaceGrant(ResourceType::WORK_FOLDER, $folder->getId(), $workspace->getId())) {
                return true;
            }
            $folder = $folder->getParent();
        }

        return false;
    }

    private function hasWorkspaceGrant(
        ResourceType $type,
        \Shared\Domain\ValueObjects\Id $resourceId,
        \Shared\Domain\ValueObjects\Id $workspaceId,
    ): bool {
        foreach ($this->grants?->ofResource($type, $resourceId) ?? [] as $grant) {
            if (
                $grant->getPrincipalType() === PrincipalType::WORKSPACE
                && $grant->getPrincipalId()->equals($workspaceId)
            ) {
                return true;
            }
        }

        return false;
    }
}
