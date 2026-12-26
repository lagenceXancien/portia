<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Access\Application\Services\ResourceMoveService;
use Access\Application\Services\WorkFolderLinkAccessService;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\{Content, Title};
use Doctrine\ORM\EntityManagerInterface;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\{CreateWorkFolderTaskRequestHandler, TaskAssignee};
use Presentation\Services\{ProjectFiling, TaskNotices};
use Presentation\Validation\ValidationException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\{WorkFolderLinkRepositoryInterface, WorkFolderRepositoryInterface, WorkFolderTaskRepositoryInterface};
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the chat may do to the documents of the conversation's project (essai 17/12): file one in a subfolder,
 * bring one up to date in place, set an old version aside. Each with the person's own rights, nothing deleted.
 */
final class ProjectDocuments
{
    /** Where versions no longer of use go: a plain subfolder, so anyone takes them back out by hand. */
    public const ARCHIVES = 'Archives';

    public function __construct(
        private LibraryItemRepositoryInterface $library,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $service,
        private WorkFolderLinkRepositoryInterface $links,
        private AccessDecisionService $access,
        private ResourceMoveService $moves,
        private WorkFolderLinkAccessService $linkAccess,
        private EditorDocumentRevisionService $revisions,
        private EntityManagerInterface $em,
        private TaskAssignee $assignees,
        private TaskNotices $notices,
        private WorkFolderTaskRepositoryInterface $tasks,
        private ?MissionSourceEvents $events = null,
    ) {
    }

    /** A document of this project or its subfolders that the person may read, or change. */
    public function item(string $id, WorkFolderEntity $project, UserEntity $user, AccessCapability $for = AccessCapability::READ): AbstractLibraryItemEntity
    {
        try {
            $item = $this->library->ofId(new Id($id));
        } catch (Throwable) {
            $item = null;
        }
        $folder = $item?->getWorkFolder();
        while ($folder !== null && !$folder->getId()->equals($project->getId())) {
            $folder = $folder->getParent();
        }
        if ($item === null || $folder === null || $item->isTrashed() || $item->hasMeta('work_folder_task_id') || !$this->access->isGranted(AccessCapability::READ, $user, $item)) {
            throw new ValidationException('No document with this id in the project: take it from the project\'s list.', 'document_id');
        }
        if (!$this->access->isGranted($for, $user, $item)) {
            throw new ValidationException('The person may not change this document.', 'document_id');
        }

        return $item;
    }

    /** The document of exactly this name the person may change, so that an update is not one more copy. */
    public function named(string $title, WorkFolderEntity $project, UserEntity $user): ?DocumentEntity
    {
        $wanted = mb_strtolower(trim($title));
        foreach ($wanted === '' ? [] : MissionTools::documentsIn($this->library, $project->getWorkspace(), $project) as [$item]) {
            if ($item instanceof DocumentEntity && !$item->isTrashed() && mb_strtolower(trim((string) $item->getTitle()->value)) === $wanted
                && $item->getSourceFile() === null && $this->access->isGranted(AccessCapability::EDIT, $user, $item)) {
                return $item;
            }
        }

        return null;
    }

    /** New text in place; what it said before stays in its versions. */
    public function rewrite(DocumentEntity $document, string $title, string $content, UserEntity $user): void
    {
        $this->revisions->record($document, $user, 'before_chat_update');
        if (trim($title) !== '') {
            $document->setTitle(new Title(mb_substr(trim($title), 0, 255)));
        }
        $document->setContent(new Content(trim($content)));
        $document->setEditorValue(
            (new EditorDocumentFormatter())->rewritten($document->getEditorValue(), trim($content)),
        );
        $this->em->flush();
    }

    /** The project itself, or its subfolder of this name; « 4. Recommandation » answers to « recommandation » too. */
    public function folder(WorkFolderEntity $project, string $name, UserEntity $user, bool $make = false): WorkFolderEntity
    {
        $name = trim($name);
        if ($name === '' || self::bare($name) === self::bare($project->getName())) {
            return $project;
        }
        $names = [];
        foreach ($this->subfolders($project) as $folder) {
            if (self::bare($folder->getName()) === self::bare($name) && $this->access->isGranted(AccessCapability::READ, $user, $folder)) {
                return $folder;
            }
            $names[] = $folder->getName();
        }
        if (!$make) {
            throw new ValidationException('No subfolder « ' . $name . ' ». Subfolders: ' . (implode(', ', $names) ?: 'none') . '.', 'folder');
        }

        return $this->make($project->getWorkspace(), $name, $user, $project);
    }

    public function make(WorkspaceEntity $workspace, string $name, UserEntity $user, ?WorkFolderEntity $parent = null): WorkFolderEntity
    {
        if ($parent !== null && !$this->access->isGranted(AccessCapability::CREATE_CHILD, $user, $parent)) {
            throw new ValidationException('The person may not create a folder here.', 'folder');
        }
        $made = $this->service->create($workspace, WorkFolderType::PROJECT, mb_substr(trim($name), 0, 120), $user, parent: $parent);
        $this->access->invalidateCache();
        $this->events?->folderCreated($made);

        return $made;
    }

    /** An active project of this name at the top of the workspace, that the person may read. */
    public function project(WorkspaceEntity $workspace, string $name, UserEntity $user): ?WorkFolderEntity
    {
        foreach ($this->folders->filterByWorkspace($workspace)->filterByType(WorkFolderType::PROJECT)->filterNotTrashed()->filterRoot()->search(trim($name)) as $folder) {
            if (mb_strtolower($folder->getName()) === mb_strtolower(trim($name)) && $this->access->isGranted(AccessCapability::READ, $user, $folder)) {
                return $folder;
            }
        }

        return null;
    }

    /** Filed elsewhere in the same project. A move that changes who reads it stays the person's, who sees it on screen. */
    public function move(AbstractLibraryItemEntity $item, WorkFolderEntity $to, UserEntity $user): void
    {
        if ($item->getWorkFolder()?->getId()->equals($to->getId())) {
            return;
        }
        $preview = $this->moves->preview($user, $item, $to);
        if ($preview['requires_confirmation']) {
            throw new ValidationException('Moving « ' . $item->getTitle()->value . ' » there changes who may read it: the person does it from the project page, where Portia shows who.', 'folder');
        }
        $this->moves->move($user, $item, $to, (string) $preview['fingerprint']);
        // No event: a document tidied inside its project is not a new one for the step that waits for a document.
        (new ProjectFiling($this->folders, $this->links, $this->em, $this->linkAccess))->moved($item, $to, $user);
    }

    /** @return array<string, string|null> a task as « À faire » adds one, its person told */
    public function task(WorkFolderEntity $project, UserEntity $user, string $title, string $details, string $person, string $due): array
    {
        $day = $due !== '' ? \DateTime::createFromFormat('!Y-m-d', $due) : null;
        if (trim($title) === '' || $day === false) {
            throw new ValidationException('Give the task a name, and its date as YYYY-MM-DD or none.', 'name');
        }
        $name = static fn (UserEntity $one): string => trim($one->getFirstName()->value . ' ' . $one->getLastName()->value);
        $wanted = mb_strtolower(trim($person));
        $people = $this->assignees->candidates($project);
        $found = $wanted === '' ? [$user] : array_values(array_filter($people, static fn (UserEntity $one): bool => mb_strtolower($name($one)) === $wanted));
        $found = $found !== [] ? $found : array_values(array_filter($people, static fn (UserEntity $one): bool => str_contains(mb_strtolower($name($one)), $wanted)));
        if (count($found) !== 1) {
            throw new ValidationException('Name one person of the project: ' . implode(', ', array_map($name, array_slice($people, 0, 40))) . '.', 'person');
        }
        $task = CreateWorkFolderTaskRequestHandler::make($project, mb_substr(trim($title), 0, 255), trim($details) ?: null, $user, new EditorDocumentFormatter());
        $task->setDueAt($day)->setAssignee($found[0]);
        $this->library->add($task->getDocument());
        $this->tasks->add($task)->flush();
        $this->notices->assigned($task, $user);

        return ['id' => (string) $task->getId(), 'title' => $task->getTitle(), 'person' => $name($found[0]), 'due_at' => $due ?: null];
    }

    /** @return list<array{id: string, title: string, folder: string, updated_at: string}> */
    public function list(WorkFolderEntity $project, UserEntity $user): array
    {
        $listed = [];
        foreach (MissionTools::documentsIn($this->library, $project->getWorkspace(), $project) as [$item, $in]) {
            if ($this->access->isGranted(AccessCapability::READ, $user, $item)) {
                $listed[] = [
                    'id' => (string) $item->getId(), 'title' => (string) $item->getTitle()->value,
                    'folder' => $in->getId()->equals($project->getId()) ? '' : $in->getName(),
                    'updated_at' => ($item->getUpdatedAt() ?? $item->getCreatedAt())->format('Y-m-d H:i'),
                ];
            }
        }

        return $listed;
    }

    /** @return list<string> */
    public function folderNames(WorkFolderEntity $project, UserEntity $user): array
    {
        return array_values(array_map(static fn (WorkFolderEntity $folder): string => $folder->getName(), array_filter(
            $this->subfolders($project),
            fn (WorkFolderEntity $folder): bool => $this->access->isGranted(AccessCapability::READ, $user, $folder),
        )));
    }

    /** @return list<WorkFolderEntity> ponytail: 100 subfolders, as many levels as there are; a query when projects hold more */
    private function subfolders(WorkFolderEntity $project): array
    {
        $all = [$project];
        for ($i = 0; $i < count($all) && count($all) <= 100; ++$i) {
            foreach ($this->folders->filterByParent($all[$i])->filterNotTrashed() as $child) {
                $all[] = $child;
            }
        }

        return array_slice($all, 1);
    }

    public static function bare(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/^\s*\d+\s*[.)\-–]\s*/u', '', $name)));
    }
}
