<?php

declare(strict_types=1);

namespace WorkFolder\Application\WorkSystems;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use DateTime;
use DateTimeInterface;
use InvalidArgumentException;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderItemEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WorkSystemApplyService
{
    public function __construct(
        private WorkSystemBlueprintValidator $validator,
        private BlockRegistry $registry,
        private WorkFolderService $folderService,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderTaskRepositoryInterface $tasks,
        private WorkFolderItemRepositoryInterface $items,
        private WorkFolderContactRepositoryInterface $contacts,
        private LibraryItemRepositoryInterface $documents,
        private EditorDocumentFormatter $formatter
    ) {
    }

    /**
     * @param array<string,mixed> $blueprint
     * @return array<string,mixed>
     */
    public function apply(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $blueprint,
        ?WorkFolderEntity $rootFolder = null
    ): array {
        $blueprint = $this->validator->validate($blueprint);
        $root = $this->rootFolder($workspace, $user, $blueprint, $rootFolder);
        $phaseFolders = [];
        $reused = [];
        $created = [
            'folders' => [],
            'tasks' => [],
            'items' => [],
            'contacts' => [],
        ];

        if ($rootFolder === null) {
            $created['folders'][] = [
                'id' => (string) $root->getId(),
                'type' => $root->getType()->value,
                'name' => $root->getName(),
            ];
        }

        foreach ($blueprint['blocks'] as $block) {
            if ($block['type'] !== BlockRegistry::PHASE) {
                continue;
            }

            // The validator lists a parent phase before its sub-phases, so the
            // parent folder already exists here.
            $parentKey = $block['parent_key'] ?? '';
            $parent = $parentKey !== '' ? ($phaseFolders[$parentKey] ?? $root) : $root;

            // Dans un dossier existant, une phase du même nom est la même phase :
            // « ajoute une tâche à la phase Recette » ne crée pas un second
            // sous-dossier « Recette » (vu le 17/09 avec l'agent). Under a phase
            // created just now there is nothing to find yet.
            $canReuse = $rootFolder !== null && ($parent === $root || isset($reused[$parentKey]));
            $existing = $canReuse ? $this->existingPhase($parent, $block['title']) : null;
            if ($existing !== null) {
                $phaseFolders[$block['key']] = $existing;
                $reused[$block['key']] = true;
                continue;
            }

            $folder = $this->folderService->create(
                $workspace,
                WorkFolderType::PROJECT,
                $block['title'],
                $user,
                $block['description'] ?: null,
                WorkFolderStatus::ACTIVE,
                $parent,
                false
            );

            $phaseFolders[$block['key']] = $folder;
            $created['folders'][] = [
                'id' => (string) $folder->getId(),
                'type' => $folder->getType()->value,
                'name' => $folder->getName(),
                'block_key' => $block['key'],
                'parent_id' => (string) $parent->getId(),
            ];
        }

        foreach ($blueprint['blocks'] as $block) {
            if ($block['type'] === BlockRegistry::PHASE) {
                continue;
            }

            if (in_array($block['type'], $this->registry->taskBackedTypes(), true)) {
                $folder = $phaseFolders[$block['parent_key']] ?? null;
                if (!$folder instanceof WorkFolderEntity) {
                    throw new InvalidArgumentException('Task-backed blocks require a phase parent.');
                }

                // Même règle que pour la phase : une tâche du même titre déjà dans la
                // phase reprise n'est pas recréée (l'agent renvoie souvent l'existant).
                if (isset($reused[$block['parent_key']]) && $this->hasTask($folder, $block['title'])) {
                    $created['existing'][] = ['folder_id' => (string) $folder->getId(), 'title' => $block['title'], 'block_key' => $block['key']];
                    continue;
                }

                $task = $this->createTask($folder, $user, $blueprint, $block);
                $created['tasks'][] = [
                    'id' => (string) $task->getId(),
                    'folder_id' => (string) $folder->getId(),
                    'title' => $task->getTitle(),
                    'block_key' => $block['key'],
                    'block_type' => $block['type'],
                ];
                continue;
            }

            if (in_array($block['type'], $this->registry->itemBackedTypes(), true)) {
                $folder = $phaseFolders[$block['parent_key']] ?? reset($phaseFolders);
                if (!$folder instanceof WorkFolderEntity) {
                    throw new InvalidArgumentException('Item-backed blocks require a phase project.');
                }

                $item = $this->createItem($folder, $user, $blueprint, $block);
                $created['items'][] = [
                    'id' => (string) $item->getId(),
                    'folder_id' => (string) $folder->getId(),
                    'title' => $item->getTitle(),
                    'block_key' => $block['key'],
                    'block_type' => $block['type'],
                ];
                continue;
            }

            if ($block['type'] === BlockRegistry::CONTACT_ROLE) {
                $contact = $this->createContact($root, $block);
                $created['contacts'][] = [
                    'id' => (string) $contact->getId(),
                    'folder_id' => (string) $root->getId(),
                    'name' => $contact->getName(),
                    'role' => $contact->getRole(),
                    'block_key' => $block['key'],
                ];
            }
        }

        $this->folders->flush();
        $this->folderService->synchronizeHierarchy(
            $root,
            ...array_values($phaseFolders),
        );

        return [
            'object' => 'work_system',
            'root_folder_id' => (string) $root->getId(),
            'root_folder_href' => '/app/work-folders/' . (string) $root->getId(),
            'blueprint' => $blueprint,
            'created' => $created,
        ];
    }

    /**
     * @param array<string,mixed> $blueprint
     */
    private function hasTask(WorkFolderEntity $folder, string $title): bool
    {
        $wanted = mb_strtolower(trim($title));
        foreach ($this->tasks->filterByFolder($folder) as $task) {
            if (mb_strtolower(trim($task->getTitle())) === $wanted) {
                return true;
            }
        }

        return false;
    }

    private function existingPhase(WorkFolderEntity $root, string $title): ?WorkFolderEntity
    {
        $wanted = mb_strtolower(trim($title));
        foreach ($this->folders->filterByParent($root)->filterNotTrashed()->filterByType(WorkFolderType::PROJECT) as $child) {
            if (mb_strtolower(trim($child->getName())) === $wanted) {
                return $child;
            }
        }

        return null;
    }

    private function rootFolder(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $blueprint,
        ?WorkFolderEntity $rootFolder
    ): WorkFolderEntity {
        if ($rootFolder instanceof WorkFolderEntity) {
            if (!$rootFolder->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new InvalidArgumentException('Root folder was not found.');
            }

            if ($rootFolder->getType() !== WorkFolderType::CLIENT) {
                throw new InvalidArgumentException('A work system can only be applied to a client folder.');
            }

            if (!$rootFolder->getSummary() && ($blueprint['root']['summary'] ?? '')) {
                $rootFolder->setSummary($blueprint['root']['summary']);
            }

            return $rootFolder;
        }

        return $this->folderService->create(
            $workspace,
            WorkFolderType::CLIENT,
            $blueprint['root']['name'],
            $user,
            $blueprint['root']['summary'] ?: ($blueprint['summary'] ?: null),
            WorkFolderStatus::ACTIVE,
            null,
            false
        );
    }

    /**
     * @param array<string,mixed> $blueprint
     * @param array<string,mixed> $block
     */
    private function createTask(
        WorkFolderEntity $folder,
        UserEntity $user,
        array $blueprint,
        array $block
    ): WorkFolderTaskEntity {
        $description = $this->blockBody($block);
        $document = new DocumentEntity(
            $folder->getWorkspace(),
            $user,
            new Model(null),
            new Title($block['title'])
        );
        $document->setContent(new Content($description));
        $document->setEditorValue($this->formatter->markdownToEditorValue($description));
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setWorkFolder($folder);

        $task = new WorkFolderTaskEntity($folder, $block['title'], $document, $user);
        $task
            ->setDescription($description ?: null)
            ->setStatus(WorkFolderTaskStatus::TODO)
            ->setPriority(WorkFolderTaskPriority::NORMAL)
            ->setDueAt($this->date($block['due_at'] ?? null))
            ->setMetadata($this->metadata($blueprint, $block));

        $document->setExternalId(new ExternalId('work-system-task:' . (string) $task->getId() . ':document'));
        $document
            ->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_name', $folder->getName())
            ->addMeta('work_folder_task_id', (string) $task->getId())
            ->addMeta('work_system_title', $blueprint['title'])
            ->addMeta('work_system_block_type', $block['type'])
            ->addMeta('work_system_block_key', $block['key']);

        if ($folder->getParent()) {
            $document
                ->addMeta('work_folder_parent_id', (string) $folder->getParent()->getId())
                ->addMeta('work_folder_parent_name', $folder->getParent()->getName());
        }

        $this->documents->add($document);
        $this->tasks->add($task);

        return $task;
    }

    /**
     * @param array<string,mixed> $blueprint
     * @param array<string,mixed> $block
     */
    private function createItem(
        WorkFolderEntity $folder,
        UserEntity $user,
        array $blueprint,
        array $block
    ): WorkFolderItemEntity {
        $item = new WorkFolderItemEntity($folder, WorkFolderItemType::NOTE, $block['title'], $user);
        $item
            ->setBody($this->blockBody($block))
            ->setMetadata($this->metadata($blueprint, $block));

        $this->items->add($item);

        return $item;
    }

    /**
     * @param array<string,mixed> $block
     */
    private function createContact(WorkFolderEntity $folder, array $block): WorkFolderContactEntity
    {
        $contact = new WorkFolderContactEntity($folder, $block['title']);
        $contact
            ->setRole($block['title'])
            ->setNotes($block['description'] ?: null);

        $this->contacts->add($contact);

        return $contact;
    }

    /**
     * @param array<string,mixed> $block
     */
    private function blockBody(array $block): string
    {
        $parts = [];
        if (($block['description'] ?? '') !== '') {
            $parts[] = $block['description'];
        }

        if (($block['items'] ?? []) !== []) {
            $parts[] = implode("\n", array_map(
                static fn(string $item): string => '- ' . $item,
                $block['items']
            ));
        }

        return trim(implode("\n\n", $parts));
    }

    /**
     * @param array<string,mixed> $blueprint
     * @param array<string,mixed> $block
     * @return array<string,mixed>
     */
    private function metadata(array $blueprint, array $block): array
    {
        return [
            'source' => 'work_system',
            'work_system_version' => WorkSystemBlueprintValidator::VERSION,
            'work_system_title' => $blueprint['title'],
            'block_type' => $block['type'],
            'block_key' => $block['key'],
            'parent_key' => $block['parent_key'] ?: null,
        ] + ($block['metadata'] ?? []);
    }

    private function date(mixed $value): ?DateTimeInterface
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                return new DateTime('@' . (string) (int) $value);
            }

            return new DateTime((string) $value);
        } catch (Throwable) {
            return null;
        }
    }
}
