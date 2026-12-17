<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use Access\Domain\ValueObjects\AccessCapability;
use AgentWork\Application\ProjectDocuments;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\{ConversationEntity, DocumentEntity, MessageEntity};
use Ai\Infrastructure\Services\Tools\{CallResponse, ToolInterface};
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Validation\ValidationException;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The project's own gestures in the chat (essai 17/12): create it, file, rename, update, set aside. Nothing is deleted. */
final class ProjectFilesTool implements ToolInterface
{
    public const KEY = 'project_files';

    /** @param callable(Permission, UserEntity, WorkspaceEntity|WorkFolderEntity): bool|null $may */
    public function __construct(private ProjectDocuments $documents, private EntityManagerInterface $em, private $may = null)
    {
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return 'Creates the conversation\'s project and keeps its documents in order, with the person\'s rights. '
            . 'action "create_project": a new project (name), and this conversation goes in it when it was in none, so a process can be launched right after; an existing project of that name is found again, not made twice. '
            . 'action "list": the subfolders and documents of the project, with their ids. '
            . 'action "create_folder": a subfolder (name). '
            . 'action "move": files documents (document_ids) in a subfolder (folder, made if missing; empty for the project itself). '
            . 'action "rename": one document (document_ids with one id, name). '
            . 'action "update": replaces the whole text of one document in place (document_ids with one id, content in Markdown; its former text stays in its versions). '
            . 'action "archive": sets former versions aside in the « Archives » subfolder (document_ids); anyone takes them back out. Nothing is ever deleted. '
            . 'action "create_task": a task in the project (name, person, due_date, content for the details), the person being told. '
            . 'To change something already written, update that document instead of saving one more; never leave two versions of the same thing side by side. '
            . 'Move, rename or archive only what the person asked for or agreed to.';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['create_project', 'list', 'create_folder', 'move', 'rename', 'update', 'archive', 'create_task']],
                'name' => ['type' => 'string', 'description' => 'For "create_project", "create_folder", "rename" and "create_task": the name.'],
                'folder' => ['type' => 'string', 'description' => 'For "move": the subfolder\'s name.'],
                'document_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The documents, by the ids "list" gives.'],
                'content' => ['type' => 'string', 'description' => 'For "update": the full new text, in Markdown. For "create_task": what is to be done.'],
                'person' => ['type' => 'string', 'description' => 'For "create_task": who does it, by name; empty for the person who asks.'],
                'due_date' => ['type' => 'string', 'description' => 'For "create_task": YYYY-MM-DD, or empty.'],
            ],
            'required' => ['action'],
        ];
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }

    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $params ??= [];
        $action = (string) ($params['action'] ?? 'list');
        $folder = $conversation->getWorkFolder();
        $project = $folder?->getRootProject() ?? $folder;
        try {
            $answer = $action === 'create_project'
                ? $this->createProject($conversation, $workspace, $user, trim((string) ($params['name'] ?? '')))
                : $this->inProject($action, $project, $workspace, $user, $params);
        } catch (ValidationException $error) {
            $answer = ['error' => $error->getMessage()];
        } catch (Throwable $error) {
            error_log('project files tool ' . $action . ': ' . $error->getMessage());
            $answer = ['error' => 'This could not be done. Say so plainly.'];
        }

        return new CallResponse((string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), new CreditCount(0));
    }

    /** @return array<string, mixed> */
    private function createProject(ConversationEntity $conversation, WorkspaceEntity $workspace, UserEntity $user, string $name): array
    {
        if ($name === '') {
            throw new ValidationException('Give the project a name.', 'name');
        }
        $found = $this->documents->project($workspace, $name, $user);
        if ($found === null && !$this->may(Permission::WORK_FOLDER_EDIT, $user, $workspace)) {
            throw new ValidationException('The person may not create a project in this workspace.', 'name');
        }
        $project = $found ?? $this->documents->make($workspace, $name, $user);
        // A conversation already in a project stays there, and one that new people would read is moved by hand.
        if ($conversation->getWorkFolder() === null) {
            try {
                $this->documents->move($conversation, $project, $user);
            } catch (ValidationException) {
                // Said below: the person puts it there themself, and sees who will read it.
            }
        }

        return [
            'status' => $found === null ? 'project_created' : 'project_found',
            'project' => ['id' => (string) $project->getId(), 'name' => $project->getName()],
            'conversation_in_project' => $conversation->getWorkFolder()?->getId()->equals($project->getId()) === true,
        ];
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    private function inProject(string $action, ?WorkFolderEntity $project, WorkspaceEntity $workspace, UserEntity $user, array $params): array
    {
        if ($project === null || !$project->getWorkspace()->getId()->equals($workspace->getId())
            || !$this->may(Permission::WORK_FOLDER_READ, $user, $project)) {
            throw new ValidationException('This conversation is in no project: create one with "create_project", or the person picks one with « + », then « Projet ».', 'project');
        }
        if ($action === 'list') {
            return ['project' => $project->getName(), 'folders' => $this->documents->folderNames($project, $user), 'documents' => $this->documents->list($project, $user)];
        }
        if (!$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            throw new ValidationException('The person may not change this project.', 'project');
        }
        $name = trim((string) ($params['name'] ?? ''));
        if ($action === 'create_folder') {
            if ($name === '') {
                throw new ValidationException('Give the folder a name.', 'name');
            }

            return ['status' => 'folder_ready', 'folder' => $this->documents->folder($project, $name, $user, true)->getName()];
        }
        if ($action === 'create_task') {
            return ['status' => 'task_created', 'task' => $this->documents->task($project, $user, $name, (string) ($params['content'] ?? ''), (string) ($params['person'] ?? ''), trim((string) ($params['due_date'] ?? '')))];
        }
        $ids = array_slice(array_values(array_unique(array_filter((array) ($params['document_ids'] ?? []), 'is_string'))), 0, 30);
        if ($ids === [] || (in_array($action, ['rename', 'update'], true) && count($ids) !== 1)) {
            throw new ValidationException('Give document_ids, as "list" gives them (one only to rename or update).', 'document_ids');
        }
        // Every one checked before any is touched.
        $need = in_array($action, ['move', 'archive'], true) ? AccessCapability::MOVE : AccessCapability::EDIT;
        $items = array_map(fn (string $id) => $this->documents->item($id, $project, $user, $need), $ids);
        if ($action === 'move' || $action === 'archive') {
            $to = $this->documents->folder($project, $action === 'archive' ? ProjectDocuments::ARCHIVES : (string) ($params['folder'] ?? ''), $user, true);
            $done = [];
            foreach ($items as $item) {
                try {
                    $this->documents->move($item, $to, $user);
                    $done[] = (string) $item->getTitle()->value;
                } catch (ValidationException $error) {
                    return ['error' => $error->getMessage(), 'already_moved' => $done];
                }
            }

            return ['status' => $action === 'archive' ? 'archived' : 'moved', 'folder' => $to->getName(), 'documents' => $done];
        }
        $item = $items[0];
        if (!$item instanceof DocumentEntity) {
            throw new ValidationException('Only a document can be renamed or updated here.', 'document_ids');
        }
        $content = trim((string) ($params['content'] ?? ''));
        if ($action === 'rename' ? $name === '' : $content === '') {
            throw new ValidationException($action === 'rename' ? 'Give the new name.' : 'Give the full new text in content.', $action === 'rename' ? 'name' : 'content');
        }
        if ($action === 'update' && $item->getAttachment() !== null) {
            throw new ValidationException('This document is a file: its text cannot be replaced here.', 'document_ids');
        }
        if ($action === 'rename') {
            $item->setTitle(new \Ai\Domain\ValueObjects\Title(mb_substr($name, 0, 255)));
            $this->em->flush();
        } else {
            $this->documents->rewrite($item, $name, $content, $user);
        }

        return ['status' => $action === 'rename' ? 'renamed' : 'updated', 'document' => ['id' => (string) $item->getId(), 'title' => (string) $item->getTitle()->value]];
    }

    private function may(Permission $permission, UserEntity $user, WorkspaceEntity|WorkFolderEntity $subject): bool
    {
        if ($this->may !== null) {
            return ($this->may)($permission, $user, $subject);
        }
        $access = \Access\Domain\ValueObjects\AccessPolicyMode::current() === \Access\Domain\ValueObjects\AccessPolicyMode::ENFORCE
            ? \Application::make(WorkFolderAccessControl::class)
            : new WorkFolderAccessControl();

        return $access->isGranted($permission, $user, $subject);
    }
}
