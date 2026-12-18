<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\{ConversationEntity, DocumentEntity, MessageEntity};
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Infrastructure\Services\Tools\{CallException, CallResponse, ToolInterface};
use Locale;
use Presentation\AccessControls\{Permission, WorkFolderAccessControl};
use Presentation\Services\ProcessRuns;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Intl\Languages;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\{WorkFolderRepositoryInterface, WorkFolderTaskRepositoryInterface};
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lets the LLM propose 1 to 4 tailored follow-up suggestions at the very end of a reply,
 * while the SERVER validates permissions, resolves real workspace targets (folders, tasks,
 * documents, process runs/steps, links, delete actions), and compiles each proposal into a
 * safe, verified, executable UI action rendered as Claude-style `↳ ...` rows.
 *
 * Terminates the turn immediately via CallException(..., handledInUi: true) so there is
 * zero extra LLM round-trip and zero raw JSON flashing during streaming.
 */
final class SuggestFollowUpsTool implements ToolInterface
{
    public const KEY = 'suggest_follow_ups';

    public function __construct(
        private ProcessRuns $runs,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $items,
    ) {
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return 'Proposes 1 to 4 tailored, clickable follow-up actions displayed below your final reply as clean Claude-style rows (↳ ...). '
            . 'The server validates and wires the real executable action behind each item (sending a follow-up prompt, focusing the reply box, '
            . 'opening a project folder, opening a task or document, opening process phases, retrying or skipping a blocked step, stopping a process, '
            . 'deleting a draft/task with confirmation, or opening a verified link). '
            . 'Call this ONLY at the very end of your final answer — AFTER writing your complete reply text and AFTER finishing all other tool calls. '
            // Essai 15/12: Opus wrote its answer inside its thinking, then called this: the person read nothing.
            . 'Your reply must be visible text of this turn, never only in your thinking: the person does not see your thinking. '
            . 'NEVER call it in the same tool batch as another tool (like workflow, web_search, or call_agent) and NEVER when calling ask_questions.';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 4,
                    'description' => '1 to 4 context-specific next steps in the user\'s language, ordered from most helpful to optional.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'label' => [
                                'type' => 'string',
                                'description' => 'Natural, concise, context-tailored action label in the user\'s language (max 90 chars).',
                            ],
                            'kind' => [
                                'type' => 'string',
                                'enum' => [
                                    'prompt',
                                    'reply',
                                    'open_folder',
                                    'open_task',
                                    'open_document',
                                    'open_process',
                                    'choose_option',
                                    'retry_step',
                                    'skip_step',
                                    'stop_process',
                                    'delete_item',
                                    'link',
                                ],
                                'description' => 'Action type the server will wire behind the click.',
                            ],
                            'prompt' => [
                                'type' => 'string',
                                'description' => 'For kind="prompt": the exact follow-up message sent when clicked (defaults to label).',
                            ],
                            'prefill' => [
                                'type' => 'string',
                                'description' => 'For kind="reply": optional short prefix placed into the message box.',
                            ],
                            'folder_id' => [
                                'type' => 'string',
                                'description' => 'For kind="open_folder": optional project/folder ID (defaults to current project).',
                            ],
                            'task_id' => [
                                'type' => 'string',
                                'description' => 'For kind="open_task" or kind="delete_item" (target_type="task"): task ID (defaults to the current active process task for open_task).',
                            ],
                            'document_id' => [
                                'type' => 'string',
                                'description' => 'For kind="open_document" or kind="delete_item" (target_type="document"): document ID.',
                            ],
                            'run_id' => [
                                'type' => 'string',
                                'description' => 'For process actions (open_process, retry_step, skip_step, stop_process): optional run ID (defaults to the project\'s active/blocked run).',
                            ],
                            'node_id' => [
                                'type' => 'string',
                                'description' => 'For retry_step / skip_step / choose_option: optional step node ID (defaults to the currently blocked/active step).',
                            ],
                            'option_index' => [
                                'type' => 'integer',
                                'description' => 'For kind="choose_option": 0-based index of the choice option to select on the active choice step.',
                            ],
                            'target_type' => [
                                'type' => 'string',
                                'enum' => ['task', 'document'],
                                'description' => 'For kind="delete_item": whether to delete a task or a document.',
                            ],
                            'href' => [
                                'type' => 'string',
                                'description' => 'For kind="link": safe relative /app/... route or https:// URL.',
                            ],
                            'primary' => [
                                'type' => 'boolean',
                                'description' => 'True on the single most helpful next action (optional).',
                            ],
                        ],
                        'required' => ['label', 'kind'],
                    ],
                ],
            ],
            'required' => ['items'],
        ];
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        $language = self::resolveLanguageName($message);
        $langLine = $language !== null
            ? "Write every follow-up label in {$language} (unless the person explicitly writes in another language)."
            : 'Write every follow-up label in the language of the conversation.';

        return <<<TXT
DYNAMIC FOLLOW-UP ACTIONS (`suggest_follow_ups`):
At the end of your final reply (whenever helpful next steps exist — especially after launching, updating, or unblocking a process, producing a deliverable, or answering a substantive question), call `suggest_follow_ups` with 2 to 4 concrete, tailored next actions. {$langLine}
- Call `suggest_follow_ups` ONLY AFTER your complete answer text has been written and AFTER all other tool calls are finished — NEVER in the same batch as another tool (`workflow`, `call_agent`, `web_search`, etc.) and NEVER when calling `ask_questions`.
- Choose the exact `kind` that fits each suggestion so the server builds the real executable action behind the click:
  * `prompt` — ask you to do something concrete next (e.g., draft a WhatsApp/email for this specific prospect, prepare a discovery call script, analyze another angle).
  * `reply` — invite the person to type, paste, or attach information directly in the message box.
  * `open_task` — open the active task in the side pane. Only for a task that must be opened to be done
    (a prepared mail to read before approving, a form to fill, a file to attach). NEVER for a step the person
    can answer by writing to you: suggest that answer as a `prompt` instead.
  * `open_folder` — open the project folder directly.
  * `open_document` — open a specific document in the editor.
  * `open_process` — open the process Phases pane.
  * `retry_step` / `skip_step` / `stop_process` — act directly on a blocked or active process step.
  * `delete_item` — delete a specific draft document or task (the UI always asks confirmation first).
  * `link` — open a safe internal `/app/...` page or `https://` URL.
- Tailor every label to the exact prospect, project, or context (never repeat generic boilerplate labels).
- Suggest only what moves the work forward: a decision to give, something to produce, a missing piece to
  provide. Never an action that only shows what the conversation already shows (open the process, the task,
  the folder) unless the person has to look at it to decide. Fewer suggestions, or none, beat a useless one.
TXT;
    }

    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $rawItems = is_array($params['items'] ?? null) ? $params['items'] : [];
        $built = $this->compile($rawItems, $conversation, $workspace, $user);

        throw new CallException(self::buildPayload($built), handledInUi: true);
    }

    /** @param list<array<string, mixed>> $items */
    public static function buildPayload(array $items): string
    {
        return (string) json_encode(['items' => array_values($items)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Validates, authorizes, and compiles LLM proposals into verified executable UI actions.
     *
     * @param array<int, mixed> $rawItems
     * @return list<array<string, mixed>>
     */
    public function compile(
        array $rawItems,
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): array {
        $folder = $conversation->getWorkFolder();
        $project = $folder?->getRootProject() ?? $folder;
        $compiled = [];
        $seenLabels = [];

        foreach (array_slice($rawItems, 0, 4) as $index => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $label = trim((string) ($raw['label'] ?? ''));
            $kind = trim((string) ($raw['kind'] ?? ''));
            if ($label === '' || $kind === '') {
                continue;
            }
            $label = mb_substr($label, 0, 120);
            $dedupKey = mb_strtolower($label);
            if (isset($seenLabels[$dedupKey])) {
                continue;
            }

            $action = match ($kind) {
                'prompt' => $this->buildPrompt($raw, $label),
                'reply' => $this->buildReply($raw, $label),
                'open_folder' => $this->buildOpenFolder($raw, $label, $folder, $workspace, $user),
                'open_task' => $this->buildOpenTask($raw, $label, $project, $workspace, $user),
                'open_document' => $this->buildOpenDocument($raw, $label, $workspace),
                'open_process' => $this->buildOpenProcess($raw, $label, $project, $workspace, $user),
                'choose_option' => $this->buildChooseOption($raw, $label, $project, $workspace, $user),
                'retry_step' => $this->buildProcessAdapt($raw, $label, 'retry', $project, $workspace, $user),
                'skip_step' => $this->buildProcessAdapt($raw, $label, 'pass', $project, $workspace, $user),
                'stop_process' => $this->buildStopProcess($raw, $label, $project, $workspace, $user),
                'delete_item' => $this->buildDeleteItem($raw, $label, $workspace, $user),
                'link' => $this->buildLink($raw, $label),
                default => null,
            };

            if ($action === null) {
                continue;
            }

            $seenLabels[$dedupKey] = true;
            $compiled[] = [
                'id' => 'fu-' . ($index + 1) . '-' . substr(sha1($kind . '|' . $label), 0, 6),
                'label' => $label,
                'primary' => !empty($raw['primary']),
            ] + $action;
        }

        // If no item was flagged primary, promote the first item for calm visual hierarchy.
        if ($compiled !== [] && !array_filter($compiled, static fn (array $item): bool => !empty($item['primary']))) {
            $compiled[0]['primary'] = true;
        }

        return $compiled;
    }

    /** @return array<string, mixed>|null */
    private function buildPrompt(array $raw, string $label): ?array
    {
        $prompt = trim((string) ($raw['prompt'] ?? $label));
        if ($prompt === '') {
            return null;
        }

        return [
            'kind' => 'prompt',
            'prompt' => mb_substr($prompt, 0, 1000),
        ];
    }

    /** @return array<string, mixed> */
    private function buildReply(array $raw, string $label): array
    {
        $prefill = trim((string) ($raw['prefill'] ?? ''));

        return array_filter([
            'kind' => 'reply',
            'prefill' => $prefill !== '' ? mb_substr($prefill, 0, 400) : null,
        ], static fn (mixed $v): bool => $v !== null);
    }

    /** @return array<string, mixed>|null */
    private function buildOpenFolder(
        array $raw,
        string $label,
        ?WorkFolderEntity $conversationFolder,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $target = $conversationFolder;
        $folderId = trim((string) ($raw['folder_id'] ?? ''));
        if ($folderId !== '') {
            try {
                $target = $this->folders->ofId(new Id($folderId));
            } catch (Throwable) {
                return null;
            }
        }
        if ($target === null
            || !$target->getWorkspace()->getId()->equals($workspace->getId())
            || !$this->may(Permission::WORK_FOLDER_READ, $user, $target)) {
            return null;
        }

        return [
            'kind' => 'link',
            'href' => '/app/work-folders/' . (string) $target->getId(),
            'external' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildOpenTask(
        array $raw,
        string $label,
        ?WorkFolderEntity $project,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $taskId = trim((string) ($raw['task_id'] ?? ''));
        if ($taskId === '' && $project !== null && $this->may(Permission::WORK_FOLDER_READ, $user, $project)) {
            $run = $this->resolveRun($raw, $project, $workspace, ['active', 'blocked']);
            if ($run !== null) {
                foreach ((array) ($run['payload']['steps'] ?? []) as $step) {
                    if (is_array($step) && ($step['status'] ?? '') === 'active' && !empty($step['task_id'])) {
                        $taskId = (string) $step['task_id'];
                        break;
                    }
                }
            }
        }
        if ($taskId === '') {
            return null;
        }

        try {
            $task = $this->tasks->ofId(new Id($taskId));
        } catch (Throwable) {
            return null;
        }
        $taskFolder = $task->getFolder();
        if (!$taskFolder->getWorkspace()->getId()->equals($workspace->getId())
            || !$this->may(Permission::WORK_FOLDER_READ, $user, $taskFolder)) {
            return null;
        }

        return [
            'kind' => 'open_task',
            'task_id' => (string) $task->getId(),
            'folder_id' => (string) $taskFolder->getId(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildOpenDocument(array $raw, string $label, WorkspaceEntity $workspace): ?array
    {
        $docId = trim((string) ($raw['document_id'] ?? ''));
        if ($docId === '') {
            return null;
        }
        try {
            $item = $this->items->ofId(new Id($docId));
        } catch (Throwable) {
            return null;
        }
        if (!$item instanceof DocumentEntity || !$item->getWorkspace()->getId()->equals($workspace->getId())) {
            return null;
        }

        return [
            'kind' => 'link',
            'href' => '/app/editor/' . (string) $item->getId(),
            'external' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildOpenProcess(
        array $raw,
        string $label,
        ?WorkFolderEntity $project,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        if ($project === null || !$this->may(Permission::WORK_FOLDER_READ, $user, $project)) {
            return null;
        }
        $run = $this->resolveRun($raw, $project, $workspace, ['blocked', 'active', 'done']);
        if ($run === null) {
            return null;
        }

        return [
            'kind' => 'open_process',
            'run_id' => (string) $run['id'],
            'folder_id' => (string) ($run['payload']['folder_id'] ?? $project->getId()),
            'name' => (string) ($run['payload']['name'] ?? ''),
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildChooseOption(
        array $raw,
        string $label,
        ?WorkFolderEntity $project,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        if ($project === null || !$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            return null;
        }
        $run = $this->resolveRun($raw, $project, $workspace, ['active']);
        if ($run === null) {
            return null;
        }
        $steps = (array) ($run['payload']['steps'] ?? []);
        $nodes = (array) ($run['payload']['nodes'] ?? []);
        $nodeId = trim((string) ($raw['node_id'] ?? ''));
        if ($nodeId === '') {
            foreach ($steps as $id => $step) {
                $node = (array) ($nodes[$id] ?? []);
                if (is_array($step) && ($step['status'] ?? '') === 'active' && ($node['type'] ?? '') === 'choice') {
                    $nodeId = (string) $id;
                    break;
                }
            }
        }
        if ($nodeId === '') {
            return null;
        }
        $node = (array) ($nodes[$nodeId] ?? []);
        $options = (array) ($node['config']['options'] ?? []);
        $index = isset($raw['option_index']) ? (int) $raw['option_index'] : -1;
        if ($index < 0 || !array_key_exists($index, $options)) {
            return null;
        }

        return [
            'kind' => 'process_choose',
            'run_id' => (string) $run['id'],
            'node_id' => $nodeId,
            'option' => $index,
            'folder_id' => (string) ($run['payload']['folder_id'] ?? $project->getId()),
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildProcessAdapt(
        array $raw,
        string $label,
        string $action,
        ?WorkFolderEntity $project,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        if ($project === null || !$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            return null;
        }
        $run = $this->resolveRun($raw, $project, $workspace, ['blocked', 'active']);
        if ($run === null) {
            return null;
        }

        $nodeId = trim((string) ($raw['node_id'] ?? ''));
        $steps = (array) ($run['payload']['steps'] ?? []);
        if ($nodeId === '') {
            foreach ($steps as $id => $step) {
                if (is_array($step) && ($step['status'] ?? '') === 'blocked') {
                    $nodeId = (string) $id;
                    break;
                }
            }
        }
        if ($nodeId === '') {
            return null;
        }
        $stepStatus = (string) (($steps[$nodeId]['status'] ?? ''));
        if ($action === 'retry' && $stepStatus !== 'blocked') {
            return null;
        }
        if ($action === 'pass' && !in_array($stepStatus, ['blocked', 'active'], true)) {
            return null;
        }

        return [
            'kind' => 'process_adapt',
            'action' => $action === 'pass' && $stepStatus === 'active' ? 'skip' : $action,
            'run_id' => (string) $run['id'],
            'node_id' => $nodeId,
            'folder_id' => (string) ($run['payload']['folder_id'] ?? $project->getId()),
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildStopProcess(
        array $raw,
        string $label,
        ?WorkFolderEntity $project,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        if ($project === null || !$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            return null;
        }
        $run = $this->resolveRun($raw, $project, $workspace, ['active', 'blocked']);
        if ($run === null) {
            return null;
        }

        return [
            'kind' => 'stop_process',
            'run_id' => (string) $run['id'],
            'folder_id' => (string) ($run['payload']['folder_id'] ?? $project->getId()),
            'name' => (string) ($run['payload']['name'] ?? ''),
            'confirm' => true,
        ];
    }

    /** @return array<string, mixed>|null */
    private function buildDeleteItem(
        array $raw,
        string $label,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $targetType = trim((string) ($raw['target_type'] ?? ''));
        if ($targetType === 'task') {
            $taskId = trim((string) ($raw['task_id'] ?? ''));
            if ($taskId === '') {
                return null;
            }
            try {
                $task = $this->tasks->ofId(new Id($taskId));
            } catch (Throwable) {
                return null;
            }
            $taskFolder = $task->getFolder();
            if (!$taskFolder->getWorkspace()->getId()->equals($workspace->getId())
                || !$this->may(Permission::WORK_FOLDER_EDIT, $user, $taskFolder)) {
                return null;
            }

            return [
                'kind' => 'delete_item',
                'target_type' => 'task',
                'target_id' => (string) $task->getId(),
                'target_title' => $task->getTitle(),
                'confirm' => true,
            ];
        }

        if ($targetType === 'document') {
            $docId = trim((string) ($raw['document_id'] ?? ''));
            if ($docId === '') {
                return null;
            }
            try {
                $item = $this->items->ofId(new Id($docId));
            } catch (Throwable) {
                return null;
            }
            if (!$item instanceof DocumentEntity || !$item->getWorkspace()->getId()->equals($workspace->getId())) {
                return null;
            }
            $docFolder = $item->getWorkFolder();
            if ($docFolder !== null && !$this->may(Permission::WORK_FOLDER_EDIT, $user, $docFolder)) {
                return null;
            }

            return [
                'kind' => 'delete_item',
                'target_type' => 'document',
                'target_id' => (string) $item->getId(),
                'target_title' => (string) ($item->getTitle()->value ?? ''),
                'confirm' => true,
            ];
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function buildLink(array $raw, string $label): ?array
    {
        $href = trim((string) ($raw['href'] ?? ''));
        if ($href === '') {
            return null;
        }
        // Allow only verified internal `/app/...` routes (no traversal, no protocol-relative) or `https://` URLs.
        if (str_starts_with($href, '/app/') && !str_contains($href, '..') && !str_starts_with($href, '//')) {
            return [
                'kind' => 'link',
                'href' => $href,
                'external' => false,
            ];
        }
        if (str_starts_with($href, 'https://') && filter_var($href, FILTER_VALIDATE_URL) !== false) {
            return [
                'kind' => 'link',
                'href' => $href,
                'external' => true,
            ];
        }

        return null;
    }

    /**
     * @param list<string> $preferredStatuses
     * @return array<string, mixed>|null
     */
    private function resolveRun(
        array $raw,
        WorkFolderEntity $project,
        WorkspaceEntity $workspace,
        array $preferredStatuses,
    ): ?array {
        $runId = trim((string) ($raw['run_id'] ?? ''));
        if ($runId !== '') {
            try {
                $run = $this->runs->get($runId, (string) $workspace->getId());
                $folderId = (string) ($run['parent_id'] ?? $run['payload']['folder_id'] ?? '');
                if ($folderId === (string) $project->getId() && in_array((string) ($run['status'] ?? ''), $preferredStatuses, true)) {
                    return $run;
                }
            } catch (Throwable) {
                return null;
            }

            return null;
        }

        foreach ($preferredStatuses as $wanted) {
            foreach ($this->runs->ofFolder($project) as $candidate) {
                if (($candidate['status'] ?? '') === $wanted) {
                    try {
                        return $this->runs->get((string) $candidate['id'], (string) $workspace->getId());
                    } catch (Throwable) {
                        continue;
                    }
                }
            }
        }

        return null;
    }

    private function may(Permission $permission, UserEntity $user, WorkFolderEntity $folder): bool
    {
        $access = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            ? \Application::make(WorkFolderAccessControl::class)
            : new WorkFolderAccessControl();

        return $access->isGranted($permission, $user, $folder);
    }

    private static function resolveLanguageName(?MessageEntity $message): ?string
    {
        $code = $message?->getUser()?->getLanguage()?->value
            ?? $message?->getConversation()?->getUser()?->getLanguage()?->value;
        if (!is_string($code) || $code === '') {
            return null;
        }
        $primary = Locale::getPrimaryLanguage($code);
        if (!$primary || !Languages::exists($primary)) {
            return null;
        }

        return Languages::getName($primary, 'en');
    }
}
