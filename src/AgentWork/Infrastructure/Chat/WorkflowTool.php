<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use Access\Domain\ValueObjects\{AccessCapability, AccessPolicyMode};
use AgentWork\Application\{AgentQuestions, ProjectDocuments};
use AgentWork\Domain\MissionException;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\{ConversationEntity, DocumentEntity, MessageEntity};
use Ai\Infrastructure\Services\Tools\{CallResponse, ToolInterface};
use Billing\Domain\ValueObjects\CreditCount;
use Locale;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Services\{ProcessRuns, ProcessSteps, ProcessTemplates};
use Presentation\Validation\ValidationException;
use Symfony\Component\Intl\Languages;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A workflow (a published process) launched, followed and stopped from the Chat (lot 11.1 of « Projets »): a project
 * starts nothing, the conversation does. It works in the conversation's project, with the same rights as the
 * project's own page, and the run keeps the conversation it was launched from.
 */
final class WorkflowTool implements ToolInterface
{
    public const KEY = 'workflow';

    public function __construct(
        private ProcessRuns $runs,
        private ProcessTemplates $templates,
        private ?\AgentWork\Application\AgentApprovals $approvals = null,
        private ?AgentQuestions $questions = null,
        private ?ProjectDocuments $documents = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return 'Launches and follows the workspace\'s workflows (its published processes) in the conversation\'s project. '
            . 'action "list": the workflows the person may launch, with the questions each asks at launch, and those under '
            . 'way in the project. action "launch": starts one (process_id, and answers keyed by question '
            . 'label; fill first every answer the person already gave, here or in the project, and ask only '
            . 'for those still missing; when launch '
            . 'questions are unanswered, collect them with ask_questions instead of a plain bullet list — '
            . 'all of them in one call, one question each with its own label and options, '
            . 'never two merged nor one answered for the person (not even a date); for open-ended free-text '
            . 'questions (like a prospect name, email, date, or custom brief), pass options=[] with allow_other=true instead of '
            . 'inventing dummy radio options; for categorical questions, provide 2 to 6 concrete options with allow_other=true). action "status": where the runs of the project stand. '
            . 'action "retry": retries a blocked step (run_id, optional node_id, and optional document_title + document_content to save a brief or missing information the person just provided in Chat straight into the project folder before restarting the step). '
            . 'action "save_document": saves a drafted document directly into the active process project folder (document_title + document_content, optional run_id) and immediately advances any waiting "document" step without leaving Chat. Say in which subfolder (folder) the step or the person wants it. A document of the same title is brought up to date in place, its former text kept in its versions; document_id alone hands in a document, slides or page already in the project. '
            . 'action "answer_step": answers the step that waits for the person, straight from the conversation, exactly like its task\'s buttons (run_id and node_id optional when one step waits for them): '
            . 'answer "done" for a task or a meeting (« c\'est fait », « j\'ai relu », « réunion tenue »), "approve" or "refuse" (+ reason, required to refuse) for an approval, '
            . 'option_index for a choice, "yes" / "changes" / "refused" (+ reason as the note) for a client\'s answer, values (by question label) for questions to fill, person for someone to designate, '
            . 'tasks (title, person, due or due_days, message) for work to hand out, date (YYYY-MM-DD, the day it '
            . 'was held) and reason as the note for a presentation; one still to come leaves the step open, so say '
            . 'it waits. Fill them from what the person already said here and from known_answers; ask, in one '
            . 'message, only for what is truly missing, never guess a date or a person. '
            . 'Work handed out holds back what follows until every task is done: say it, and pass wait=false when the next steps can start now. A validation an Agent asked the person for (a task « … » the Agent gave them) is answered the same way: "approve" or "refuse" (+ reason), with task_id when several wait. Call it as soon as the person says, in their own words, that the step is done or gives its answer: '
            . 'never send them to a button for what they just told you. Only when the step needs something the conversation cannot carry (a mail to read before approving) does the result say to open the task. '
            . 'action "answer_agent": hands the person\'s answers to the Agent that asked (agent_questions): answers_to_agent, one per question, in order, in their words or one of its options; task_id when several Agents wait. Answer all its questions at once: ask the person first for those they did not answer. '
            . 'action "stop": stops a run (run_id), only once the person has said yes to stopping it. A workflow needs '
            . 'the conversation to be in a project: if it is in none, create it with `project_files` when the person named one or asked for it, else ask which, or to choose one with the « + » button of the message '
            . 'box, then « Projet » (recette 08/12: name no other button, there is none). After "launch", the '
            . 'process card above the message box carries the active step\'s buttons (16/12); also end your reply '
            . 'by calling suggest_follow_ups with the active step\'s action (open_task with task_id, or '
            . 'choose_option with node_id + option_index) so the person can act straight from the conversation too. '
            . 'Never invent a workflow that the list does not give. To the person, a workflow is a '
            . '« process » (« processus » in French, as the Processes page names it): never say « workflow ».';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['list', 'launch', 'status', 'retry', 'save_document', 'answer_step', 'answer_agent', 'stop']],
                'process_id' => ['type' => 'string', 'description' => 'For "launch": the workflow\'s id, as "list" gives it.'],
                'answers' => [
                    'type' => 'object',
                    'description' => 'For "launch": the answers to its launch questions, by question label.',
                    'additionalProperties' => ['type' => 'string'],
                ],
                'run_id' => ['type' => 'string', 'description' => 'For "stop", "retry", or "save_document": the run id, as "status" gives it (optional for "retry"/"save_document" when one run is active/blocked).'],
                'node_id' => ['type' => 'string', 'description' => 'For "retry": optional blocked step id (defaults to the run\'s currently blocked step).'],
                'document_title' => ['type' => 'string', 'description' => 'For "retry" or "save_document": title for the document to save into the project folder.'],
                'document_content' => ['type' => 'string', 'description' => 'For "retry" or "save_document": full Markdown text of the document or brief saved into the project folder.'],
                'answer' => ['type' => 'string', 'enum' => ['done', 'approve', 'refuse', 'yes', 'changes', 'refused'], 'description' => 'For "answer_step": the person\'s answer (see the action).'],
                'folder' => ['type' => 'string', 'description' => 'For "save_document": the subfolder it goes in, by name (made if missing).'],
                'document_id' => ['type' => 'string', 'description' => 'For "save_document": a document already in the project, to update (with document_content) or to hand in as it is.'],
                'values' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'For "answer_step" on questions to fill: the answers, by question label.'],
                'person' => ['type' => 'string', 'description' => 'For "answer_step" on someone to designate: their name, among the step\'s people.'],
                'tasks' => ['type' => 'array', 'description' => 'For "answer_step" on work to hand out.', 'items' => ['type' => 'object', 'properties' => [
                    'title' => ['type' => 'string'], 'person' => ['type' => 'string', 'description' => 'A name among the step\'s people.'],
                    'due_days' => ['type' => 'integer', 'description' => 'Days from today, 0 for no date.'],
                    'due' => ['type' => 'string', 'description' => 'The day it is due when the person gave one, YYYY-MM-DD.'],
                    'message' => [
                        'type' => 'string',
                        'description' => 'The brief: what is expected, from what the person and the project say.',
                    ],
                ], 'required' => ['title', 'person']]],
                'wait' => ['type' => 'boolean', 'description' => 'For work handed out: false when what follows starts without waiting for these tasks.'],
                'date' => ['type' => 'string', 'description' => 'For "answer_step" on a presentation: the day it was held, YYYY-MM-DD.'],
                'answers_to_agent' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For "answer_agent": one answer per question, in order.'],
                'option_index' => ['type' => 'integer', 'description' => 'For "answer_step" on a choice: the 0-based index of the option in the step\'s options.'],
                'task_id' => ['type' => 'string', 'description' => 'For "answer_step" on a validation an Agent asked for, when several wait: its task id.'],
                'reason' => ['type' => 'string', 'description' => 'For "answer_step": the person\'s reason or note, in their words (required to refuse an approval).'],
            ],
            'required' => ['action'],
        ];
    }

    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $action = (string) ($params['action'] ?? 'list');
        $folder = $conversation->getWorkFolder();
        // A conversation filed in a folder works for its project: a run starts on a project or a team.
        $project = $folder?->getRootProject() ?? $folder;
        try {
            $answer = $this->runs->inChat((string) $conversation->getId(), fn (): array => match ($action) {
                'launch' => $this->launch($project, $conversation, $workspace, $user, $params ?? []),
                'status' => $this->status($project, $user),
                'retry' => $this->retry($params ?? [], $project, $workspace, $user),
                'save_document' => $this->saveDocument($params ?? [], $project, $workspace, $user),
                'answer_step' => $this->answerStep($params ?? [], $project, $workspace, $user),
                'stop' => $this->stop((string) ($params['run_id'] ?? ''), $project, $workspace, $user),
                'answer_agent' => $this->answerAgent($params ?? [], $project, $user),
                default => $this->list($project, $workspace, $user),
            });
            $asked = $this->agentQuestions($project, $user);
            if ($asked !== []) {
                $answer['agent_questions'] = $asked;
            }
        } catch (ValidationException $error) {
            $answer = ['error' => $error->getMessage()];
        } catch (Throwable $error) {
            error_log('workflow tool ' . $action . ': ' . $error->getMessage());
            $answer = ['error' => 'The workflow could not be reached. Nothing changed.'];
        }

        return new CallResponse((string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), new CreditCount(0));
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        $language = self::resolveLanguageName($message);
        $langLine = $language !== null
            ? "Always write in {$language} (unless the person explicitly writes in another language)."
            : 'Always write in the language of the conversation.';
        $pressed = $this->pressedProcess($message);

        return <<<TXT
PROCESSES:
The person, you and the workspace's Agents share one conversation: speak as a colleague would, in plain words, without
forced enthusiasm. {$langLine}

{$pressed}When you launch a process or report its progress with the `workflow` tool:
- Read `active_steps` and `next_steps` from the tool result and speak from the actual situation: the client, the
  project, the brief, the step's instructions.
- If a human task was just created for the person (`assigned_to_user: true`): clearly explain why this task was just created for them right now (do not assume they expected a task), give the brief context, translate the step's title and instructions into concrete, practical advice tailored to this specific situation (for example suggesting a quick call, email, or WhatsApp message to gather what is needed or what to keep in mind), and state an unambiguous "Definition of Done" and that they can simply tell you here once it is done (or use the task's button) to trigger the next step automatically (mentioning concretely what comes next or who takes over from `next_steps`).
- If a task was created for a teammate (`assigned_to_user: false` with `assignee_name`): tell the person clearly who received the task, what that colleague will handle, and that things will continue automatically once they finish.
- If an AI Agent is taking over right now (`type: "agent"`): explain concretely what the Agent is starting on for this
  project. Its card is in the conversation: its questions show there and what the person types reaches it.
- While a process step's Agent is under way or waits for an answer, NEVER start the same work again with `call_agent` (that runs a second Agent and makes two versions): if the person gives it something to take into account, say it reaches the Agent from its card in the conversation, or answer its question there.
- If a process step is blocked asking for missing information (such as a brief or client details) and the person
  provides that information in the Chat: call `workflow(action="retry", run_id=..., document_title=...,
  document_content=...)` to file their brief/details directly into the project folder and restart the blocked step
  automatically, then say it is saved and under way again.
- If the result has `agent_questions`, an Agent is stopped until the person answers: give every one of its questions, not only the first. When their words, now or earlier in this conversation, answer them, call `workflow(action="answer_agent", ...)` at once; never file a document to pass an answer on.
- A refused step comes back to be done again: if you made what was refused, offer to redo it, or redo it when the reason tells you what to change. Never hand it back to the person.
- Say something is sent, filed, attached or done only when a tool result says so. When a search failed or was not made, say it, and never write its absence of result as a fact. When the person says they sent something and you hold a tool to see it, look before noting it; if you do not find it, say so and let them decide.
- When the person tells you a step that waits for them is done, or gives its answer (« j'ai relu le devis, c'est bon », « on approuve », « le client veut des changements »): call `workflow(action="answer_step", ...)` right away and say what happens next; never tell them to click « Marquer comme terminée » for what they just said. Ask first only when their words leave the answer unclear.
- If an active process step is waiting for a document (`type: "document"`) and the person asks you to draft, structure, or file it in the project folder: call `workflow(action="save_document", document_title=..., document_content=..., folder=...)` to file the complete Markdown document straight into the project folder and automatically advance the process, then call `suggest_follow_ups` with `open_document` (using `saved_document.id`) plus the next active step's action (`open_task` or `choose_option`)!
- A short paragraph or a few lines, no technical identifier. Mention the process name naturally so it stays clickable.
TXT;
    }

    /** The process whose « Launch » the person pressed last here: another may bear its name (29/12). */
    private function pressedProcess(?MessageEntity $message): string
    {
        while ($message !== null && !is_string($message->getMeta('process_launch'))) {
            $message = $message->getParent();
        }
        $workspace = $message?->getConversation()->getWorkspace();
        if ($workspace === null) {
            return '';
        }
        $names = array_column($this->templates->all((string) $workspace->getId()), 'name', 'id');
        $pressed = $message->getMeta('process_launch');

        return isset($names[$pressed])
            ? "The person pressed « Launch » on the process « {$names[$pressed]} », process_id {$pressed}: launch that "
                . "very one, even when others bear the same name, and do not mention those.\n\n"
            : '';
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

    /** @return array<string, mixed> */
    private function list(?WorkFolderEntity $project, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $workflows = [];
        foreach ($this->templates->all((string) $workspace->getId()) as $process) {
            if ($project !== null && !$this->runs->mayLaunch($process, $project, $user)) {
                continue;
            }
            $workflows[] = [
                'id' => $process['id'], 'name' => $process['name'],
                'about' => (string) ($process['description'] ?? ''),
                'asks_at_launch' => array_map(
                    static fn (array $question): array => array_filter([
                        'label' => $question['label'] ?? '', 'type' => $question['type'] ?? 'text',
                        'options' => $question['options'] ?? null,
                    ]),
                    array_values(array_filter((array) ($process['ask'] ?? []), 'is_array')),
                ),
            ];
        }

        return ['project' => $project?->getName(), 'workflows' => $workflows]
            + ($project === null ? ['note' => 'This conversation is in no project: one must be chosen before a launch.'] : [])
            + ($project !== null && $this->may(Permission::WORK_FOLDER_READ, $user, $project) ? $this->status($project, $user) : []);
    }

    /** @return array<string, mixed> */
    private function launch(
        ?WorkFolderEntity $project,
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $params,
    ): array {
        if ($project === null) {
            return ['error' => 'This conversation is in no project. Ask the person to choose one with the « + » button of the message box, then « Projet », then launch.'];
        }
        if (!$project->getWorkspace()->getId()->equals($workspace->getId()) || !$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            return ['error' => 'The person cannot work in this project, so cannot launch a workflow in it.'];
        }
        $answers = array_map('strval', array_filter((array) ($params['answers'] ?? []), 'is_scalar'));
        $run = $this->runs->launch(
            (string) ($params['process_id'] ?? ''),
            $project,
            $user,
            answers: $answers,
            conversationId: (string) $conversation->getId(),
        );

        return [
            'status' => 'launched',
            'run' => [
                'id' => $run['id'],
                'name' => $run['payload']['name'],
                'folder_id' => (string) $project->getId(),
                'project' => $project->getName(),
            ],
        ] + $this->describeActiveState($run, $user);
    }

    /**
     * Gives the model real, live context about what just became active after launch
     * (human task vs teammate task vs AI Agent step, its instructions, and what comes next)
     * so it can coach the person naturally like a colleague instead of reciting a bare status.
     *
     * @return array<string, mixed>
     */
    private function describeActiveState(array $run, UserEntity $user): array
    {
        $payload = (array) ($run['payload'] ?? []);
        $nodes = (array) ($payload['nodes'] ?? []);
        $edges = (array) ($payload['edges'] ?? []);
        $steps = (array) ($payload['steps'] ?? []);
        $answers = (array) ($payload['answers'] ?? []);
        $userId = (string) $user->getId();

        $activeSteps = [];
        foreach ($steps as $nodeId => $step) {
            if (!is_array($step) || !in_array((string) ($step['status'] ?? ''), ['active', 'blocked'], true)) {
                continue;
            }
            $rawNode = $nodes[$nodeId] ?? null;
            if (!is_array($rawNode)) {
                continue;
            }
            $node = ProcessSteps::filled($rawNode, $answers);
            $config = (array) ($node['config'] ?? []);
            $type = (string) ($node['type'] ?? 'task');
            $instructions = trim((string) ($config['message'] ?? $config['prompt'] ?? $config['description'] ?? ''));

            // Immediate downstream step(s) so the colleague can tell the person what happens once this step completes.
            $nextSteps = [];
            foreach ($edges as $edge) {
                if (!is_array($edge) || (string) ($edge['from'] ?? '') !== (string) $nodeId) {
                    continue;
                }
                $targetId = (string) ($edge['to'] ?? '');
                $targetRaw = $nodes[$targetId] ?? null;
                if (!is_array($targetRaw) || in_array((string) ($targetRaw['type'] ?? ''), ['start', 'end'], true)) {
                    continue;
                }
                $target = ProcessSteps::filled($targetRaw, $answers);
                $nextSteps[] = array_filter([
                    'label' => (string) ($target['label'] ?? $target['type'] ?? ''),
                    'type' => (string) ($target['type'] ?? ''),
                    'phase' => trim((string) ($target['config']['phase'] ?? '')),
                ], static fn (mixed $v): bool => $v !== '');
            }

            $assigneeId = (string) ($step['assignee'] ?? '');
            $options = $type === 'choice'
                ? array_values(array_filter(array_map('strval', (array) ($config['options'] ?? [])), static fn (string $o): bool => trim($o) !== ''))
                : [];
            $activeSteps[] = array_filter([
                'node_id' => (string) $nodeId,
                'label' => (string) ($node['label'] ?? $type),
                'type' => $type,
                'status' => (string) ($step['status'] ?? 'active'),
                'phase' => trim((string) ($config['phase'] ?? '')),
                'instructions' => $instructions !== '' ? mb_substr($instructions, 0, 800) : null,
                'has_task' => !empty($step['task_id']),
                'task_id' => !empty($step['task_id']) ? (string) $step['task_id'] : null,
                'options' => $options !== [] ? $options : null,
                'assigned_to_user' => $assigneeId !== '' ? $assigneeId === $userId : null,
                'assignee_name' => is_string($step['assignee_name'] ?? null) && $step['assignee_name'] !== '' ? $step['assignee_name'] : null,
                'questions' => $type === 'ask' ? array_map(static fn (array $q): array => array_filter([
                    'label' => (string) ($q['label'] ?? ''), 'type' => (string) ($q['type'] ?? 'text'), 'options' => array_values((array) ($q['options'] ?? [])),
                ]), array_values((array) ($config['questions'] ?? []))) : null,
                'people' => in_array($type, [ProcessTemplates::DESIGNATE, 'share'], true)
                    ? array_values(array_filter(array_column((array) ($step['candidates'] ?? []), 'name'))) : null,
                'due_days' => isset($config['due_days']) && (int) $config['due_days'] > 0 ? (int) $config['due_days'] : null,
                'next_steps' => $nextSteps !== [] ? array_slice($nextSteps, 0, 3) : null,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');
        }

        if ($activeSteps === []) {
            return [];
        }
        $known = array_filter(array_column($answers, 'value', 'label'), static fn (mixed $value): bool => (string) $value !== '');

        return ['active_steps' => $activeSteps] + ($known !== [] ? ['known_answers' => $known] : []);
    }

    /** @return array<string, mixed> */
    private function status(?WorkFolderEntity $project, UserEntity $user): array
    {
        if ($project === null || !$this->may(Permission::WORK_FOLDER_READ, $user, $project)) {
            return ['runs' => []];
        }
        $userId = (string) $user->getId();
        $runs = [];
        foreach ($this->runs->ofFolder($project) as $run) {
            $steps = [];
            foreach ($run['nodes'] as $node) {
                if (in_array($node['type'], ['start', 'end'], true)) {
                    continue;
                }
                $step = (array) (((array) $run['steps'])[$node['id']] ?? []);
                $stepStatus = (string) ($step['status'] ?? 'not reached');
                $config = (array) ($node['config'] ?? []);
                $isActive = in_array($stepStatus, ['active', 'blocked'], true);
                $instructions = $isActive ? trim((string) ($config['message'] ?? $config['prompt'] ?? $config['description'] ?? '')) : '';
                $assigneeId = (string) ($step['assignee'] ?? '');
                $steps[] = array_filter([
                    'node_id' => $isActive ? (string) ($node['id'] ?? '') : null,
                    'label' => (string) ($node['label'] ?? $node['type']),
                    'type' => $isActive ? (string) ($node['type'] ?? '') : null,
                    'status' => $stepStatus,
                    'phase' => $isActive ? trim((string) ($config['phase'] ?? '')) : null,
                    'with' => $step['assignee_name'] ?? null,
                    'assigned_to_user' => $isActive && $assigneeId !== '' ? $assigneeId === $userId : null,
                    'instructions' => $instructions !== '' ? mb_substr($instructions, 0, 800) : null,
                    'reason_detail' => $stepStatus === 'blocked' && is_string($step['reason_detail'] ?? null) && $step['reason_detail'] !== '' ? $step['reason_detail'] : null,
                ], static fn (mixed $v): bool => $v !== null && $v !== '');
            }
            $runs[] = ['id' => $run['id'], 'name' => $run['name'], 'status' => $run['status'], 'steps' => $steps];
        }

        return ['runs' => array_slice($runs, 0, 10)];
    }

    /** @return array<string, mixed> */
    private function retry(array $params, ?WorkFolderEntity $project, WorkspaceEntity $workspace, UserEntity $user): array
    {
        if ($project === null || !$project->getWorkspace()->getId()->equals($workspace->getId())
            || !$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            return ['error' => 'The person cannot update a workflow in this project.'];
        }

        $runId = trim((string) ($params['run_id'] ?? ''));
        if ($runId === '') {
            foreach ($this->runs->ofFolder($project) as $candidate) {
                if (($candidate['status'] ?? '') === 'blocked') {
                    $runId = (string) $candidate['id'];
                    break;
                }
            }
        }
        if ($runId === '') {
            return ['error' => 'No blocked process step was found in this project.'];
        }

        $run = $this->runs->get($runId, (string) $workspace->getId());
        if ((string) ($run['parent_id'] ?? $run['payload']['folder_id'] ?? '') !== (string) $project->getId()) {
            return ['error' => 'This run does not belong to the current project.'];
        }

        $nodeId = trim((string) ($params['node_id'] ?? ''));
        if ($nodeId === '') {
            foreach ((array) ($run['payload']['steps'] ?? []) as $id => $step) {
                if (is_array($step) && ($step['status'] ?? '') === 'blocked') {
                    $nodeId = (string) $id;
                    break;
                }
            }
        }
        if ($nodeId === '') {
            return ['error' => 'This process has no blocked step to retry.'];
        }

        $savedDocument = null;
        $docContent = trim((string) ($params['document_content'] ?? ''));
        if ($docContent !== '') {
            $docTitle = trim((string) ($params['document_title'] ?? ''));
            if ($docTitle === '') {
                $docTitle = 'Brief — ' . $project->getName();
            }
            $savedDocument = $this->runs->saveDocument($run, $docTitle, $docContent, $user);
        }

        $run = $this->runs->unblock($run, $nodeId, $user, true, true);

        return array_filter([
            'status' => 'retried',
            'run' => [
                'id' => $run['id'],
                'name' => $run['payload']['name'],
                'folder_id' => (string) $project->getId(),
                'project' => $project->getName(),
            ],
            'saved_document' => $savedDocument,
        ], static fn (mixed $v): bool => $v !== null) + $this->describeActiveState($run, $user);
    }

    /**
     * Files a drafted document directly into the active process's project folder and advances any waiting document step.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function saveDocument(array $params, ?WorkFolderEntity $project, WorkspaceEntity $workspace, UserEntity $user): array
    {
        if ($project === null || !$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            return ['error' => 'You cannot save a document into this project from this conversation.'];
        }

        $docContent = trim((string) ($params['document_content'] ?? ''));
        $docId = trim((string) ($params['document_id'] ?? ''));
        if ($docContent === '' && $docId === '') {
            return ['error' => 'Provide document_content to save the document into the project folder.'];
        }

        $runId = trim((string) ($params['run_id'] ?? ''));
        if ($runId === '') {
            foreach ($this->runs->ofFolder($project) as $candidate) {
                if (in_array($candidate['status'] ?? '', ['active', 'blocked'], true)) {
                    $runId = (string) $candidate['id'];
                    break;
                }
            }
        }
        if ($runId === '') {
            return ['error' => 'No active process was found in this project.'];
        }

        $run = $this->runs->get($runId, (string) $workspace->getId());
        if ((string) ($run['parent_id'] ?? $run['payload']['folder_id'] ?? '') !== (string) $project->getId()) {
            return ['error' => 'This run does not belong to the current project.'];
        }

        $docTitle = trim((string) ($params['document_title'] ?? ''));
        if ($docTitle === '') {
            $docTitle = $project->getName();
        }

        $into = trim((string) ($params['folder'] ?? ''));
        $into = $into !== '' ? $this->documents?->folder($project, $into, $user, true) : null;
        $known = $docId !== ''
            ? $this->documents?->item($docId, $project, $user, $docContent !== '' ? AccessCapability::EDIT : AccessCapability::READ)
            : $this->documents?->named((string) ($params['document_title'] ?? ''), $project, $user);
        if ($docId !== '' && $known === null) {
            return ['error' => 'No document with this id in the project.'];
        }
        if ($known !== null) {
            if ($docContent !== '') {
                if (!$known instanceof DocumentEntity || $known->getSourceFile() !== null) {
                    return ['error' => 'This document is a file or slides: its text cannot be replaced here. Save a new one, then archive the former with `project_files`.'];
                }
                $this->documents->rewrite($known, (string) ($params['document_title'] ?? ''), $docContent, $user);
            }
            if ($into !== null) {
                $this->documents->move($known, $into, $user);
            }
            $result = [
                'document' => ['id' => (string) $known->getId(), 'title' => (string) $known->getTitle()->value,
                    'folder' => $known->getWorkFolder()?->getName() ?? $project->getName(), 'updated_in_place' => $docContent !== ''],
                'run' => $this->runs->documentReady($run, $known),
            ];
        } else {
            $result = $this->runs->saveDocumentAndAdvance($run, $docTitle, $docContent, $user, true, $into);
        }
        $advanced = $result['run'];

        return [
            'status' => 'saved_document',
            'run' => [
                'id' => $advanced['id'],
                'name' => $advanced['payload']['name'],
                'folder_id' => (string) $project->getId(),
                'project' => $project->getName(),
            ],
            'saved_document' => $result['document'],
        ] + $this->describeActiveState($advanced, $user);
    }

    /**
     * The person's answer to the step that waits for them, given in the conversation: the same services, and so
     * the same rights (the step's assignee or the launcher), as the task's buttons.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function answerStep(array $params, ?WorkFolderEntity $project, WorkspaceEntity $workspace, UserEntity $user): array
    {
        if ($project === null || !$this->may(Permission::WORK_FOLDER_READ, $user, $project)) {
            return ['error' => 'The person cannot answer a step in this project.'];
        }
        if (trim((string) ($params['task_id'] ?? '')) !== '') {
            return $this->answerAgentApproval($params, $project, $user)
                ?? ['error' => 'No open validation with this task_id waits for the person in this project.'];
        }
        $userId = (string) $user->getId();
        $runId = trim((string) ($params['run_id'] ?? ''));
        $nodeId = trim((string) ($params['node_id'] ?? ''));
        if ($runId === '' || $nodeId === '') {
            // The one step that waits for this person, when the model did not say which.
            $waiting = [];
            foreach ($this->runs->ofFolder($project) as $candidate) {
                if ($runId !== '' && (string) $candidate['id'] !== $runId) {
                    continue;
                }
                foreach ((array) $candidate['steps'] as $id => $step) {
                    // An Agent's step is the Agent's to finish, not the person's: what it asked them is its own task (essai 15/12).
                    if (is_array($step) && ($step['status'] ?? '') === 'active' && ($nodeId === '' || (string) $id === $nodeId)
                        && ($candidate['payload']['nodes'][$id]['type'] ?? '') !== 'agent'
                        && in_array($userId, array_map('strval', (array) ($step['assignees'] ?? [$step['assignee'] ?? ''])), true)) {
                        $waiting[] = [(string) $candidate['id'], (string) $id];
                    }
                }
            }
            if ($waiting === []) {
                $agentAnswer = $this->answerAgentApproval($params, $project, $user);
                if ($agentAnswer !== null) {
                    return $agentAnswer;
                }
            }
            if (count($waiting) !== 1) {
                return ['error' => $waiting === []
                    ? 'No step waits for the person in this project. Call "status" to see where the runs stand.'
                    : 'Several steps wait for the person: give run_id and node_id, as "status" gives them.'];
            }
            [$runId, $nodeId] = $waiting[0];
        }
        $run = $this->runs->get($runId, (string) $workspace->getId());
        if ((string) ($run['parent_id'] ?? $run['payload']['folder_id'] ?? '') !== (string) $project->getId()) {
            return ['error' => 'This run does not belong to the current project.'];
        }
        $type = (string) ($run['payload']['nodes'][$nodeId]['type'] ?? '');
        $answer = (string) ($params['answer'] ?? '');
        $reason = trim((string) ($params['reason'] ?? ''));
        $run = match (true) {
            in_array($type, ['task', 'meeting'], true) || ($type === 'document' && !empty($run['payload']['steps'][$nodeId]['document_id'])) => $this->runs->complete($run, $nodeId, $user),
            $type === ProcessTemplates::CHOICE && isset($params['option_index']) => $this->runs->choose($run, $nodeId, $user, (int) $params['option_index'], $reason),
            $type === ProcessTemplates::CHOICE => throw new ValidationException('Give option_index: the 0-based index of the person\'s answer among the step\'s options.', 'answer'),
            in_array($type, ['approval', 'action'], true) && $answer === 'refuse' && $reason === '' => throw new ValidationException('Ask the person why they refuse: a refusal needs a reason.', 'answer'),
            in_array($type, ['approval', 'action'], true) && $answer === 'approve' && $this->runs->approvalMail($run, $nodeId, $user) !== null
                => throw new ValidationException('This approval sends a prepared mail: the person opens the task to read it before approving (suggest open_task).', 'answer'),
            in_array($type, ['approval', 'action'], true) && in_array($answer, ['approve', 'refuse'], true) => $this->runs->decide($run, $nodeId, $user, $answer === 'approve', $reason),
            $type === 'client' && in_array($answer, ['yes', 'changes', 'refused'], true) => $this->clientAnswer($run, $nodeId, $user, $answer, $reason),
            $type === 'ask' => $this->filled($run, $nodeId, $project, $user, (array) ($params['values'] ?? [])),
            $type === ProcessTemplates::DESIGNATE => $this->runs->designate($run, $nodeId, $user, $this->personOf($run, $nodeId, (string) ($params['person'] ?? '')), $reason),
            $type === 'share' => $this->runs->share($run, $nodeId, $user, array_map(fn (array $task): array => [
                'title' => (string) ($task['title'] ?? ''), 'due_days' => (int) ($task['due_days'] ?? 0),
                'due' => (string) ($task['due'] ?? ''), 'message' => (string) ($task['message'] ?? ''),
                'person' => $this->personOf($run, $nodeId, (string) ($task['person'] ?? '')),
            ], array_values(array_filter((array) ($params['tasks'] ?? []), 'is_array'))), ($params['wait'] ?? true) !== false),
            $type === 'present' => $this->runs->presentedLive($run, $nodeId, $user, (string) ($params['date'] ?? ''), $reason),
            $type === 'document' => throw new ValidationException('This step waits for a document: draft it with the person, then call "save_document".', 'answer'),
            default => throw new ValidationException('This step is answered from its task (suggest open_task with its task_id).', 'answer'),
        };

        return [
            'status' => 'answered',
            'run' => ['id' => $run['id'], 'name' => $run['payload']['name'], 'project' => $project->getName()],
        ] + ($type !== 'share' ? [] : ['note' => ($params['wait'] ?? true) !== false
            ? 'What follows starts only once every one of these tasks is done: tell the person.'
            : 'What follows starts now, beside these tasks.'])
            + $this->describeActiveState($run, $user);
    }

    /** The questions of an « Ask » step, by whoever works in the project, as with its form. */
    private function filled(array $run, string $nodeId, WorkFolderEntity $project, UserEntity $user, array $values): array
    {
        if (!$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            throw new ValidationException('The person may not answer this step.', 'answer');
        }

        return $this->runs->fill($run, $nodeId, $user, array_map('strval', array_filter($values, 'is_scalar')));
    }

    /** The id of someone the step offers, by their name: the whole of it, or a part only one of them bears. */
    private function personOf(array $run, string $nodeId, string $name): string
    {
        $people = array_column((array) ($run['payload']['steps'][$nodeId]['candidates'] ?? []), 'name', 'id');
        $wanted = mb_strtolower(trim($name));
        $exact = array_keys(array_filter($people, static fn (string $one): bool => mb_strtolower(trim($one)) === $wanted));
        $near = $wanted === '' ? [] : array_keys(array_filter($people, static fn (string $one): bool => str_contains(mb_strtolower($one), $wanted)));
        $found = $exact !== [] ? $exact : $near;
        if (count($found) !== 1) {
            throw new ValidationException('Name one of the step\'s people: ' . implode(', ', $people) . '.', 'person');
        }

        return (string) $found[0];
    }

    /** @return list<array<string, mixed>> what the project's Agents ask this person now */
    private function agentQuestions(?WorkFolderEntity $project, UserEntity $user): array
    {
        if ($project === null || $this->questions === null || !$this->may(Permission::WORK_FOLDER_READ, $user, $project)) {
            return [];
        }

        return array_map(AgentQuestions::view(...), $this->questions->waitingFor($user, $project));
    }

    /** @return array<string, mixed> */
    private function answerAgent(array $params, ?WorkFolderEntity $project, UserEntity $user): array
    {
        $taskId = trim((string) ($params['task_id'] ?? ''));
        $waiting = $project === null || $this->questions === null || !$this->may(Permission::WORK_FOLDER_READ, $user, $project) ? []
            : array_values(array_filter($this->questions->waitingFor($user, $project), static fn ($task): bool
                => isset(AgentQuestions::view($task)['questions']) && ($taskId === '' || (string) $task->getId() === $taskId)));
        if (count($waiting) !== 1) {
            return ['error' => $waiting === [] ? 'No Agent waits for an answer from the person here.' : 'Several Agents wait: give task_id.'];
        }
        $asked = AgentQuestions::view($waiting[0]);
        $answers = array_map(static fn (mixed $one): string => is_scalar($one) ? trim((string) $one) : '', array_values((array) ($params['answers_to_agent'] ?? [])));
        $missing = array_values(array_filter($asked['questions'], static fn (int $index): bool => ($answers[$index] ?? '') === '', ARRAY_FILTER_USE_KEY));
        if ($missing !== []) {
            return ['error' => 'The Agent needs an answer to each of its questions. Ask the person for these, then call again with all of them.', 'still_to_answer' => $missing];
        }
        try {
            $sent = $this->questions->answer($waiting[0], $user, $answers);
        } catch (MissionException $error) {
            return ['error' => 'The answer did not reach the Agent (' . $error->reason . '). Nothing was sent.'];
        }

        return ['status' => $sent ? 'answer_sent' : 'already_answered', 'agent' => $asked['agent'],
            'next' => $sent ? 'The Agent goes on with this answer: say so in one sentence.' : 'It had been answered already.'];
    }

    /** A validation an Agent asked the person for, answered in their words (essai 15/12): null when none waits. */
    private function answerAgentApproval(array $params, WorkFolderEntity $project, UserEntity $user): ?array
    {
        $taskId = trim((string) ($params['task_id'] ?? ''));
        $tasks = array_values(array_filter($this->approvals?->waitingFor($user, $project) ?? [],
            static fn ($task) => $taskId === '' || (string) $task->getId() === $taskId));
        if ($tasks === []) {
            return null;
        }
        if (count($tasks) > 1) {
            return ['error' => 'Several validations wait for the person: give task_id.', 'validations' => array_map(
                static fn ($task) => ['task_id' => (string) $task->getId(), 'title' => $task->getTitle()], $tasks)];
        }
        $answer = (string) ($params['answer'] ?? '');
        $reason = trim((string) ($params['reason'] ?? ''));
        if (!in_array($answer, ['approve', 'refuse'], true)) {
            throw new ValidationException('A validation an Agent asked for is answered "approve" or "refuse".', 'answer');
        }
        if ($answer === 'refuse' && $reason === '') {
            throw new ValidationException('Ask the person why they refuse: a refusal needs a reason, the Agent reads it.', 'answer');
        }
        $this->approvals->decide($tasks[0], $user, $answer === 'approve', $reason);

        return ['status' => 'answered', 'validation' => $tasks[0]->getTitle(),
            'next' => 'The Agent that asked resumes with this answer: say so in one sentence.'];
    }

    /** A client's answer, by the same people as its buttons: the step's assignee, the launcher or an editor of the project. */
    private function clientAnswer(array $run, string $nodeId, UserEntity $user, string $answer, string $note): array
    {
        $step = (array) ($run['payload']['steps'][$nodeId] ?? []);
        $userId = (string) $user->getId();
        $assigned = in_array($userId, array_map('strval', (array) ($step['assignees'] ?? [$step['assignee'] ?? null])), true)
            || ($run['payload']['launcher_id'] ?? '') === $userId;
        if (!$assigned) {
            throw new ValidationException('Only the person this step was given to answers it.', 'answer');
        }

        return $this->runs->clientAnswered($run, $nodeId, $user, $answer === 'changes' ? 'no' : $answer, $note);
    }

    /** @return array<string, mixed> */
    private function stop(string $runId, ?WorkFolderEntity $project, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $run = $this->runs->get($runId, (string) $workspace->getId());
        // Where it was launched: a run that opened a folder of its own (08/12) works in it, still under the project.
        if ($project === null || (string) ($run['parent_id'] ?? $run['payload']['folder_id'] ?? '') !== (string) $project->getId()
            || !$this->may(Permission::WORK_FOLDER_EDIT, $user, $project)) {
            return ['error' => 'This run is not one the person may stop from this conversation.'];
        }
        $run = $this->runs->cancel($run);

        return ['status' => $run['status'] === 'cancelled' ? 'stopped' : $run['status'], 'run_id' => $run['id']];
    }

    /** The project page's own rule (AuthorizesWorkFolderAccess): the shared access when it is enforced. */
    private function may(Permission $permission, UserEntity $user, WorkFolderEntity $folder): bool
    {
        $access = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            ? \Application::make(WorkFolderAccessControl::class)
            : new WorkFolderAccessControl();

        return $access->isGranted($permission, $user, $folder);
    }
}
