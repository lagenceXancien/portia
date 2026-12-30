<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Presentation\Validation\ValidationException;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/**
 * A process launched on a folder (trou n°13), kept as a `process_run` record under that folder.
 * It holds a copy of the drawing, so editing the process later never changes a run under way.
 * The cron moves every active run each minute; a decision or a launch moves it at once.
 * Branches run side by side; a block reached again (a « no » looping back) starts again.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 * @SuppressWarnings(PHPMD.TooManyMethods)
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 */
class ProcessRuns
{
    public const KIND = 'process_run';
    /** Beside a run: the conversation one person follows it in, when they did not launch it (20/11). */
    public const THREAD = 'process_thread';
    /** « For each » reached its number of items over (08/11): the others close, the process goes on. */
    private const ENOUGH = '~enough';
    /** A block started this many times in one run is a loop no one is answering: the run stops. */
    private const MAX_REPEATS = 20;
    /** « For each » (08/11) goes through this many items at most. */
    private const MAX_ITEMS = 20;
    /** Processes that start one another at their end (07/11): a chain this long is a loop, it stops. */
    private const MAX_CHAIN = 10;
    /** The key of a process's call address (08/12): only its print is kept. */
    public const CALL_KIND = 'process_call';

    public function __construct(
        private MissionStore $store,
        private ProcessTemplates $templates,
        private ProcessSteps $steps,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $folderService,
        private UserRepositoryInterface $users,
        private WorkFolderTaskRepositoryInterface $tasks,
        private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null,
        private ?\AgentWork\Infrastructure\Chat\WorkflowThread $threads = null,
    ) {
    }

    /**
     * @param array<string, string> $answers the form filled at launch, by question; or those of the run before
     * @param bool $alone started by an event of the folder (07/11): no one chose it, no form was filled
     * @param string $conversationId the Chat conversation it was launched from (lot 11): where it is followed
     * @param bool $called started at its call address (08/12): « launched by » is for hands, the answers still count
     *
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
     */
    public function launch(
        string $processId,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        int $chain = 0,
        array $answers = [],
        bool $alone = false,
        string $conversationId = '',
        bool $called = false,
    ): array {
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $row = $this->templates->get($processId, $workspaceId);
        $process = $row['payload'];
        // Started alone (16/11): its Agents work for whoever wrote the process, not for the member who
        // happened to create the folder — Sana's client started nothing, the Agent being opened to Yves only.
        $agentsAs = $alone ? $this->author($row) ?? $launcher : $launcher;
        // « Launched by » (07/11) holds for whoever launches by hand; a process that follows another starts anyway.
        if ($chain === 0 && !$alone && !$called && !$this->mayLaunch($process, $folder, $launcher)) {
            throw new ValidationException(__('This process is launched by other people.'), 'id');
        }
        if (in_array(ProcessTemplates::TODO, array_column($process['nodes'] ?? [], 'type'), true)) {
            $message = __(
                'This process still has blocks that are not built yet, in red. '
                    . 'Replace or remove them before launching it.',
            );
            throw new ValidationException($message, 'id');
        }
        try {
            $this->steps->assertAgents($process['nodes'], $folder, $agentsAs);
        } catch (Throwable $error) {
            $message = __('An Agent of this process cannot work on its own yet.');
            throw new ValidationException($message, 'id', previous: $error);
        }
        $taskFolder = $this->taskFolder($folder, $process['name'], $launcher);
        $nodes = array_column($process['nodes'], null, 'id');
        $start = array_key_first(array_filter($nodes, static fn (array $node): bool => $node['type'] === 'start'));
        $payload = [
            'process_id' => $processId, 'name' => $process['name'], 'folder_id' => (string) $folder->getId(),
            'task_folder_id' => (string) $taskFolder->getId(), 'launcher_id' => (string) $launcher->getId(),
            'nodes' => $nodes, 'edges' => $process['edges'], 'steps' => [], 'history' => [],
            'started_at' => ProcessClock::now(),
            'phases' => (array) ($process['phases'] ?? []),
            'working_days' => ($process['working_days'] ?? false) === true,
            'then' => (string) ($process['then'] ?? ''), 'chain' => $chain,
            'answers' => self::answered((array) ($process['ask'] ?? []), $answers, $chain === 0 && !$alone, false),
            'alone' => $alone,
        ] + ($agentsAs === $launcher ? [] : ['agents_as' => (string) $agentsAs->getId()])
            + ($conversationId === '' ? [] : ['conversation_id' => $conversationId]);
        $key = 'process-run:' . bin2hex(random_bytes(8));
        $owner = (string) $launcher->getId();
        $folderId = (string) $folder->getId();
        $run = $this->store->create(self::KIND, $workspaceId, $owner, $key, $payload, $folderId, 'active');
        $run = $this->threadOf($run, $conversationId, (string) $process['name'], $taskFolder, $launcher, $chain);
        // Seen on the recette (09/11): the cron took the run between its creation and its first step, found no
        // step, closed it as done, and the launch's own save then failed. The run is held while it starts.
        $lease = $this->store->claim($run['id'], 120);
        try {
            return $this->move($this->activate($run, (string) $start, $folder, $taskFolder, $launcher), true);
        } finally {
            if ($lease !== null) {
                $this->store->release($run['id'], $lease);
            }
        }
    }

    /**
     * An event of a folder (07/11): each process that starts on it is launched on that folder, by the person
     * who created the folder. The event is heard once; a process that cannot start is left, and logged.
     */
    public function startAlone(array $event): void
    {
        $event['status'] = 'done';
        $this->store->save($event);
        try {
            $folder = $this->folders->ofId(new Id((string) ($event['payload']['folder_id'] ?? '')));
        } catch (Throwable) {
            return;
        }
        $launcher = $folder->getOwner();
        foreach ($launcher === null ? [] : $this->templates->all($event['workspace_id']) as $process) {
            $starts = $process['starts'] ?? null;
            if (!ProcessTemplates::startsOn($starts, (string) ($event['payload']['type'] ?? ''), $folder)) {
                continue;
            }
            try {
                $this->launch($process['id'], $folder, $launcher, alone: true);
            } catch (Throwable $error) {
                error_log('process ' . $process['id'] . ' did not start alone: ' . $error->getMessage());
                $this->toldNotStarted($process, $folder, $error);
            }
        }
    }

    /** A new key for the process's call address (08/12): shown once, only its print kept; the old key stops. */
    public function callKey(string $processId, string $workspaceId, UserEntity $user): string
    {
        $row = $this->templates->get($processId, $workspaceId);
        if ((string) (((array) ($row['payload']['starts'] ?? []))['event'] ?? '') !== ProcessTemplates::CALL) {
            throw new ValidationException(__('This process does not start at a call address. Say it in the Chat first.'), 'id');
        }
        $token = 'awp_' . bin2hex(random_bytes(24));
        $payload = [
            'process_id' => $processId,
            'token_hash' => hash('sha256', $token),
            'hint' => substr($token, -4),
            'created_at' => ProcessClock::now(),
        ];
        $key = 'process-call:' . $processId;
        $record = $this->store->byKey(self::CALL_KIND, $workspaceId, $key);
        if ($record === null) {
            $this->store->create(self::CALL_KIND, $workspaceId, (string) $user->getId(), $key, $payload, null, 'active');
        } else {
            $record['payload'] = $payload;
            $this->store->save($record);
        }

        return $token;
    }

    /**
     * Called at its address (08/12), as n8n's webhook: launched on the folder its start names, with the answers
     * sent, for whoever wrote it. A wrong key and an unknown process answer alike.
     *
     * @param array<string, string> $answers
     */
    public function called(string $processId, string $token, array $answers): array
    {
        try {
            $row = $this->store->get($processId);
        } catch (Throwable) {
            throw new \AgentWork\Domain\MissionException('process_not_found', 404);
        }
        $call = $this->store->byKey(self::CALL_KIND, (string) $row['workspace_id'], 'process-call:' . $processId);
        $hash = $call['payload']['token_hash'] ?? null;
        if ($call === null || $row['kind'] !== ProcessTemplates::KIND || !is_string($hash) || $token === ''
            || !hash_equals($hash, hash('sha256', $token))) {
            throw new \AgentWork\Domain\MissionException('process_not_found', 404);
        }
        $starts = (array) ($row['payload']['starts'] ?? []);
        if (($starts['event'] ?? '') !== ProcessTemplates::CALL) {
            throw new \AgentWork\Domain\MissionException('process_not_called', 409);
        }
        // ponytail: one call every 5 s per process; a quota by plan if real forms need more.
        if (ProcessClock::now() - (int) ($call['payload']['last_called_at'] ?? 0) < 5) {
            throw new \AgentWork\Domain\MissionException('process_rate_limited', 429);
        }
        $call['payload']['last_called_at'] = ProcessClock::now();
        $this->store->save($call);
        $folder = $this->folderAt((string) $row['workspace_id'], (string) ($starts['on'] ?? ''));
        $launcher = $this->author($row) ?? $folder?->getOwner();
        if ($folder === null || $launcher === null) {
            throw new \AgentWork\Domain\MissionException('process_folder_not_found', 409);
        }

        return $this->launch($processId, $folder, $launcher, answers: $answers, called: true);
    }

    /** The person who wrote the process, while still a member; null otherwise. */
    private function author(array $row): ?UserEntity
    {
        try {
            return $this->users->ofId(new Id((string) ($row['owner_id'] ?? '')));
        } catch (Throwable) {
            return null;
        }
    }

    /** A process that could not start alone says so to whoever wrote it (16/11): it failed in silence before. */
    private function toldNotStarted(array $process, WorkFolderEntity $folder, Throwable $error): void
    {
        $name = (string) ($process['name'] ?? '');
        try {
            // The list's rows carry no author: the process itself does.
            $author = $this->author($this->templates->get((string) $process['id'], (string) $folder->getWorkspace()->getId()));
            if ($author === null) {
                return;
            }
            $this->steps->tell($author, $folder, static fn (): string => sprintf(
                __('The process “%s” could not start on its own on this folder: %s'),
                $name,
                $error instanceof ValidationException ? $error->getMessage() : __('an error stopped it.'),
            ));
        } catch (Throwable $told) {
            error_log('process not started, not told: ' . $told->getMessage());
        }
    }

    /**
     * A process on its date (08/11): launched on the folder written, for whoever owns it; then its next date,
     * or done. A folder not found is said in the log, and tried again at the next date.
     */
    public function startScheduled(array $record): void
    {
        $starts = (array) ($record['payload']['starts'] ?? []);
        $next = ProcessTemplates::nextLaunch($starts, ProcessClock::now());
        $record['status'] = $next === null ? 'done' : 'pending';
        $record['next_at'] = $next ?? ProcessClock::now();
        $this->store->save($record);
        $folder = $this->folderAt($record['workspace_id'], (string) ($starts['on'] ?? ''));
        $launcher = $folder?->getOwner() ?? $folder?->getWorkspace()->getOwner();
        if ($folder === null || $launcher === null) {
            error_log('process schedule ' . $record['id'] . ': no folder « ' . ($starts['on'] ?? '') . ' »');

            return;
        }
        $this->launch((string) $record['payload']['process_id'], $folder, $launcher, alone: true);
    }

    /** The folder written « RH / Paie »: its name, and those above it when written. */
    private function folderAt(string $workspaceId, string $path): ?WorkFolderEntity
    {
        $names = array_values(array_filter(array_map(
            static fn (string $name): string => mb_strtolower(trim($name)),
            explode('/', $path),
        )));
        $last = array_pop($names);
        if ($last === null) {
            return null;
        }
        $found = $this->folders->filterByWorkspace(new Id($workspaceId))->filterNotTrashed()->search($last);
        foreach ($found as $folder) {
            $above = array_map(
                static fn (WorkFolderEntity $one): string => mb_strtolower(trim($one->getName())),
                $folder->getAncestors(),
            );
            $tail = $names === [] ? [] : array_slice($above, -count($names));
            if (mb_strtolower(trim($folder->getName())) === $last && $tail === $names) {
                return $folder;
            }
        }

        return null;
    }

    /**
     * Where each process runs and when it was last launched (lot 6 of the redesign, 09/11): the list of the
     * processes says it in its « Running » and « Last launch » columns.
     *
     * @return array<string, array{running: int, last_run_at: ?int}>
     */
    public function figures(string $workspaceId, ?string $me = null): array
    {
        // ponytail: the 500 latest runs; a process last launched before them reads as never launched.
        return self::countRuns($this->store->list(self::KIND, $workspaceId, null, 500), $me);
    }

    /**
     * The runs under way that concern « $me » (lot 11.3 of « Projets », the Chat's home): launched by them, or with a
     * step waiting for them; newest first.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Every live run (active or blocked) in the workspace that concerns « $me »,
     * sorted by action priority: blocked first, then waits_for_me, then newest active.
     * Pages SQL status-filtered batches so finished history or 500+ active runs never silently drop live work.
     *
     * @return list<array<string, mixed>>
     */
    public function allMine(string $workspaceId, string $me): array
    {
        $mine = [];
        $offset = 0;
        $batchSize = 500;
        do {
            $batch = $this->store->listByStatuses(self::KIND, $workspaceId, ['active', 'blocked'], $batchSize, $offset);
            foreach ($batch as $run) {
                if (($run['payload']['launcher_id'] ?? '') === $me || self::waitsFor($run, $me)) {
                    $mine[] = $run;
                }
            }
            $offset += count($batch);
        } while (count($batch) === $batchSize);

        usort($mine, static function (array $a, array $b) use ($me): int {
            $rank = static function (array $run) use ($me): int {
                if (($run['status'] ?? '') === 'blocked') {
                    return 0;
                }

                return self::waitsFor($run, $me) ? 1 : 2;
            };
            $byRank = $rank($a) <=> $rank($b);
            if ($byRank !== 0) {
                return $byRank;
            }
            $byCreated = ((int) ($b['created_at'] ?? 0)) <=> ((int) ($a['created_at'] ?? 0));

            return $byCreated !== 0 ? $byCreated : strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
        });

        return $mine;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function mine(string $workspaceId, string $me, int $limit = 10): array
    {
        return array_slice($this->allMine($workspaceId, $me), 0, max(1, $limit));
    }

    /** A step of the run under way waits for « $me », alone or among others (06/11). */
    public static function waitsFor(array $run, string $me): bool
    {
        if (($run['status'] ?? '') !== 'active') {
            return false;
        }
        foreach ((array) ($run['payload']['steps'] ?? []) as $nodeId => $step) {
            $node = $run['payload']['nodes'][$nodeId] ?? null;
            if (($node['type'] ?? '') === 'agent' && empty($step['asking'])) {
                continue;
            }
            $for = (array) ($step['assignees'] ?? [$step['assignee'] ?? null]);
            if (($step['status'] ?? '') === 'active' && in_array($me, $for, true)) {
                return true;
            }
        }

        return false;
    }

    /** Its steps, each one under way with its next reminder (lot 4, 16/11): the folder says « reminder on … ». */
    private static function withReminders(array $run): array
    {
        $steps = (array) $run['payload']['steps'];
        foreach ($steps as $nodeId => $step) {
            $node = $run['payload']['nodes'][$nodeId] ?? null;
            if (($step['status'] ?? '') === 'active' && $node !== null && $run['status'] === 'active') {
                $steps[$nodeId]['remind_at'] = ProcessSteps::nextReminder($run, $node, $step);
                $days = (int) ($node['config']['due_days'] ?? 0);
                if (isset($node['config']['due_on'])) {
                    $steps[$nodeId]['due_at'] = (int) $node['config']['due_on'];
                } elseif ($days > 0 && isset($step['started_at'])) {
                    $steps[$nodeId]['due_at'] = ProcessSteps::dueAt((int) $step['started_at'], $days, ProcessSteps::countsWorkingDays($run));
                }
            }
        }

        return $steps;
    }

    /**
     * The folders each process runs on now, and its latest launch.
     *
     * @param iterable<array<string, mixed>> $runs
     * And the steps under way that wait for « $me » (lot 4, 16/11): « Ce qui m'attend ».
     *
     * @return array<string, array{running: int, last_run_at: ?int, for_me: int}>
     */
    public static function countRuns(iterable $runs, ?string $me = null): array
    {
        $folders = [];
        $last = [];
        $mine = [];
        foreach ($runs as $run) {
            $processId = (string) ($run['payload']['process_id'] ?? '');
            if ($processId === '') {
                continue;
            }
            $folders[$processId] ??= [];
            if (in_array($run['status'] ?? '', ['active', 'blocked'], true)) {
                $folders[$processId][(string) ($run['payload']['folder_id'] ?? $run['parent_id'] ?? '')] = true;
            }
            foreach ($me !== null && ($run['status'] ?? '') === 'active' ? (array) ($run['payload']['steps'] ?? []) : [] as $step) {
                $for = (array) ($step['assignees'] ?? [$step['assignee'] ?? null]);
                if (($step['status'] ?? '') === 'active' && in_array($me, $for, true)) {
                    $mine[$processId] = ($mine[$processId] ?? 0) + 1;
                }
            }
            $last[$processId] = max($last[$processId] ?? 0, (int) ($run['created_at'] ?? 0));
        }
        $out = [];
        foreach ($folders as $processId => $under) {
            $out[$processId] = ['running' => count($under), 'last_run_at' => $last[$processId] ?: null, 'for_me' => $mine[$processId] ?? 0];
        }

        return $out;
    }

    /** The conversation the chat is answering in now: there, its own reply says what moved (see inChat). */
    private string $answeringIn = '';

    /**
     * What the person says in the run's own conversation is their answer, and the chat's reply tells what comes next
     * (essai 17/12): no « Task done » in their name, no relay written by another model beside that reply, which asked
     * again what had just been answered.
     */
    public function inChat(string $conversationId, callable $work): mixed
    {
        $this->answeringIn = $conversationId;
        try {
            return $work();
        } finally {
            $this->answeringIn = '';
        }
    }

    private function saidInChat(array $run): bool
    {
        return $this->answeringIn !== '' && $this->answeringIn === (string) ($run['payload']['conversation_id'] ?? '');
    }

    /** Moves the run as far as it can go now, then saves it. */
    public function advance(array $run, bool $silentChatAdvance = false): array
    {
        // A run with no step yet is still being launched (09/11): its launch moves it, never the cron.
        if ($run['status'] !== 'active' || ($run['payload']['steps'] ?? []) === []) {
            return $run;
        }
        // Seen on the recette (08/12): an approval and the minute's pass moved one run together, and the approved
        // Outlook draft was made twice. One mover at a time; a run saved since it was read is refused, as its
        // save would be, but before any block acts again.
        $lease = $this->hold($run['id']);
        try {
            if ((int) $this->store->get($run['id'])['revision'] !== (int) $run['revision']) {
                throw new \AgentWork\Domain\MissionException('concurrent_update_retry');
            }

            // Seen on the recette (11/12): a project deleted for good left its run failing each minute, for ever.
            // A run whose project is gone has nothing left to move: it stops, as when someone stops it.
            try {
                $this->folders->ofId(new Id($run['payload']['folder_id']));
            } catch (\WorkFolder\Domain\Exceptions\WorkFolderNotFoundException) {
                return $this->cancel($run);
            }

            return $this->move($run, $silentChatAdvance);
        } finally {
            $this->store->release($run['id'], $lease);
        }
    }

    private function hold(string $runId): string
    {
        // ponytail: waits 5 s at most for the other mover; one still busy (an Agent starting) makes this one retry.
        for ($try = 0; $try < 20; ++$try) {
            $lease = $this->store->claim($runId, 300);
            if ($lease !== null) {
                return $lease;
            }
            usleep(250_000);
        }

        throw new \AgentWork\Domain\MissionException('concurrent_update_retry');
    }

    /** What advance does, for whoever already holds the run (its launch). */
    private function move(array $run, bool $initialLaunch = false): array
    {
        if ($run['status'] !== 'active' || ($run['payload']['steps'] ?? []) === []) {
            return $run;
        }
        [$folder, $taskFolder, $launcher] = $this->context($run);
        $historyCountBefore = count((array) ($run['payload']['history'] ?? []));
        for ($round = 0; $round < 50; ++$round) {
            // A folder opened by the last round (08/12): what follows works in it.
            if ($run['payload']['folder_id'] !== (string) $folder->getId()) {
                [$folder, $taskFolder, $launcher] = $this->context($run);
            }
            $ended = $this->endedSteps($run, $folder, $taskFolder);
            if ($ended === []) {
                break;
            }
            foreach ($ended as $nodeId => $port) {
                $run = $this->leave($run, $nodeId, $port, $folder, $taskFolder, $launcher);
            }
        }
        $run = $this->stepsLeftAlone($run, $launcher);
        $run = $this->followUps($run, $taskFolder, $launcher);
        // An Agent step that asks (17/11): its question goes to the launcher as a task. Its trouble is never the run's.
        try {
            $asking = $this->steps->agentQuestions($run, $taskFolder, $launcher);
            foreach ((array) $run['payload']['steps'] as $nodeId => $step) {
                if (isset($step['mission_id'])) {
                    $run['payload']['steps'][$nodeId]['asking'] = in_array((string) $nodeId, $asking, true);
                }
            }
        } catch (Throwable $error) {
            error_log('process run ' . $run['id'] . ' question: ' . $error->getMessage());
        }
        $was = $run['status'];
        $run['status'] = self::status($run);
        $newlyCompleted = array_slice((array) ($run['payload']['history'] ?? []), $historyCountBefore);
        // The step is noted before its message is written, which takes seconds: the banner kept asking for what was
        // just done (audit 22/12, 5.5 s on average).
        if ($newlyCompleted !== [] && $run['status'] === 'active') {
            $run = $this->store->save($run);
        }
        $run = $this->postThreadHandoff($run, $taskFolder, $launcher, $was, $initialLaunch, $newlyCompleted);
        $run = $this->showAgents($run);
        $run['next_at'] = ProcessClock::now() + 60;
        $run = $this->store->save($run);

        return $was !== 'done' && $run['status'] === 'done' ? $this->follow($run, $folder, $launcher) : $run;
    }

    /**
     * Each Agent a step started gets its card in the run's conversation, once (essai 15/12): its work, its questions
     * and the person's messages to it then live in the chat, as for an Agent the chat calls itself.
     */
    private function showAgents(array $run): array
    {
        $conversationId = (string) ($run['payload']['conversation_id'] ?? '');
        if ($conversationId === '' || $this->threads === null) {
            return $run;
        }
        $shown = (array) ($run['payload']['thread_announced'] ?? []);
        foreach ((array) $run['payload']['steps'] as $nodeId => $step) {
            $missionId = (string) ($step['mission_id'] ?? '');
            if ($missionId === '' || ($step['status'] ?? '') !== 'active' || in_array('agent:' . $missionId, $shown, true)) {
                continue;
            }
            $node = (array) ($run['payload']['nodes'][$nodeId] ?? []);
            try {
                $this->threads->agentCard(
                    $conversationId,
                    $missionId,
                    $this->steps->agentNameFor($node, (array) $step, (string) ($run['workspace_id'] ?? '')),
                    (string) ($node['label'] ?? ''),
                );
                $shown[] = 'agent:' . $missionId;
            } catch (Throwable $error) {
                error_log('process run ' . $run['id'] . ' agent card: ' . $error->getMessage());
            }
        }
        $run['payload']['thread_announced'] = array_slice($shown, -120);

        return $run;
    }

    /**
     * Saves a document/brief supplied in Chat into the run's project folder (before retrying a blocked step)
     * and emits the folder document event so awaiting document steps recognize it immediately.
     *
     * @return array{id: string, title: string, folder: string}
     */
    public function saveDocument(array $run, string $title, string $content, UserEntity $author, ?WorkFolderEntity $into = null): array
    {
        [, $taskFolder] = $this->context($run);
        $taskFolder = $into ?? $taskFolder;
        $document = $this->steps->saveFolderDocumentEntity($taskFolder, $author, $title, $content);
        $this->missionEvents?->documentAdded($taskFolder, $document);

        return [
            'id' => (string) $document->getId(),
            'title' => (string) $document->getTitle()->value,
            'folder' => $taskFolder->getName(),
        ];
    }

    /**
     * Saves a document drafted in Chat into the run's project folder, emits `documentAdded`,
     * and advances the run right away (completing an active `document` step without leaving Chat).
     *
     * @return array{document: array{id: string, title: string, folder: string}, run: array<string, mixed>}
     */
    public function saveDocumentAndAdvance(
        array $run,
        string $title,
        string $content,
        UserEntity $author,
        bool $silentChatAdvance = true,
        ?WorkFolderEntity $into = null,
    ): array {
        $saved = $this->saveDocument($run, $title, $content, $author, $into);
        $advanced = $this->advance($run, $silentChatAdvance);

        return ['document' => $saved, 'run' => $advanced];
    }

    /**
     * A document already in the project is the one a « Document » step waits for (essai 17/12): updated in place, or
     * made as slides or a page in the conversation, which told the process nothing.
     */
    public function documentReady(array $run, \Ai\Domain\Entities\AbstractLibraryItemEntity $document): array
    {
        $folder = $document->getWorkFolder();
        if ($folder !== null) {
            $this->missionEvents?->documentAdded($folder, $document, (string) $document->getId() . ':' . bin2hex(random_bytes(4)));
        }

        return $this->advance($run, true);
    }

    /**
     * Posts deduplicated colleague handoff updates into the process's Chat conversation
     * whenever a run advances past launch (blocked step asking for info, Agent taking over,
     * new human task ready, or process finished). Never runs on initial launch where the
     * Chat model itself writes the bespoke kickoff coaching reply.
     */
    /** Unique occurrence stamp for a step so loop-back visits (e.g. "À clarifier" or refusal) re-announce cleanly. */
    private static function stepOccurrence(array $step): string
    {
        foreach (['task_id', 'mission_id', 'started_at', 'ended_at'] as $field) {
            $val = trim((string) ($step[$field] ?? ''));
            if ($val !== '' && $val !== '0') {
                return $val;
            }
        }
        $ids = array_values(array_filter(array_map('strval', (array) ($step['task_ids'] ?? []))));
        if ($ids !== []) {
            return $ids[0];
        }

        return '0';
    }

    /**
     * Posts chronological WhatsApp-style timeline events, Agent deliverable messages, and
     * warm colleague handoffs into the process conversation whenever a run advances past launch.
     *
     * @param list<array<string, mixed>> $newlyCompleted history entries added during this advance
     */
    private function postThreadHandoff(
        array $run,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
        string $previousStatus,
        bool $initialLaunch,
        array $newlyCompleted = [],
    ): array {
        $payload = (array) ($run['payload'] ?? []);
        $announced = array_values(array_filter((array) ($payload['thread_announced'] ?? []), 'is_string'));
        $known = array_fill_keys($announced, true);
        $nodes = (array) ($payload['nodes'] ?? []);
        $steps = (array) ($payload['steps'] ?? []);
        $answers = (array) ($payload['answers'] ?? []);

        $mark = static function (string $key) use (&$announced, &$known): void {
            if (!isset($known[$key])) {
                $known[$key] = true;
                $announced[] = $key;
            }
        };

        // An Agent that ends in this very move still hands its report over in the conversation.
        $agentEnded = array_filter($newlyCompleted, static fn (mixed $entry): bool => is_array($entry)
            && ($nodes[$entry['node'] ?? '']['type'] ?? '') === 'agent') !== [];
        if ($initialLaunch || ($this->saidInChat($run) && !$agentEnded)) {
            foreach ($steps as $nodeId => $step) {
                if (!is_array($step)) {
                    continue;
                }
                $st = (string) ($step['status'] ?? '');
                $occ = self::stepOccurrence($step);
                if ($st === 'active') {
                    $mark('active:' . $nodeId . ':' . $occ);
                } elseif ($st === 'blocked') {
                    $detail = trim((string) ($step['reason_detail'] ?? ''));
                    $mark('blocked:' . $nodeId . ':' . $occ . ':' . substr(sha1($detail), 0, 8));
                } elseif ($st === 'done') {
                    $mark('done:' . $nodeId . ':' . $occ);
                }
            }
            $run['payload']['thread_announced'] = array_slice($announced, -120);

            return $run;
        }

        $conversationId = (string) ($payload['conversation_id'] ?? '');
        if ($conversationId === '' || $this->threads === null) {
            return $run;
        }

        $folderName = $taskFolder->getName();
        $folderId = (string) $taskFolder->getId();
        $runName = (string) ($payload['name'] ?? '');
        $workspaceId = (string) ($run['workspace_id'] ?? '');
        $messagesToPost = [];

        $buildChoiceFollowUps = static function (
            string $nodeId,
            array $node,
            string $runId,
            string $folderId,
            ?array $composed = null,
        ) use ($answers): array {
            $options = array_values(array_filter(
                array_map('strval', (array) ($node['config']['options'] ?? [])),
                static fn (string $o): bool => trim($o) !== '',
            ));
            // The accent goes to the answer already known or concluded, to none otherwise
            // (audit 22/12: always the first).
            $suggested = self::answeredOption($options, $answers) ?? $composed['option'] ?? null;
            $items = [];
            foreach (array_slice($options, 0, 4) as $optIdx => $optLabel) {
                $items[] = [
                    'id' => 'fu-choice-' . substr(sha1($nodeId . ':' . $optIdx), 0, 6),
                    'label' => $optLabel,
                    'kind' => 'process_choose',
                    'run_id' => $runId,
                    'node_id' => $nodeId,
                    'option' => $optIdx,
                    'folder_id' => $folderId,
                    'primary' => $optIdx === $suggested,
                ];
            }

            return $items;
        };
        $knownAnswers = array_filter(
            array_column($answers, 'value', 'label'),
            static fn (mixed $value): bool => (string) $value !== '',
        );

        $resolveTaskId = static function (array $step): string {
            $single = trim((string) ($step['task_id'] ?? ''));
            if ($single !== '') {
                return $single;
            }
            foreach ((array) ($step['task_ids'] ?? []) as $tid) {
                $s = trim((string) $tid);
                if ($s !== '') {
                    return $s;
                }
            }

            return '';
        };

        $edges = (array) ($payload['edges'] ?? []);
        $launcherId = (string) $launcher->getId();

        $buildHumanStepContext = function (
            string $nodeId,
            array $node,
            array $step
        ) use (
            $run,
            $launcherId,
            $knownAnswers
        ): array {
            $type = (string) ($node['type'] ?? '');
            $label = trim((string) ($node['label'] ?? ''));
            $assignees = array_map('strval', (array) ($step['assignees'] ?? array_filter([$step['assignee'] ?? null])));
            $assignedToUser = $assignees === [] || in_array($launcherId, $assignees, true);
            $candidates = array_values(array_filter(
                (array) ($step['candidates'] ?? []),
                static fn (mixed $c): bool => is_array($c) && trim((string) ($c['id'] ?? '')) !== '' && trim((string) ($c['name'] ?? '')) !== '',
            ));
            $hasMail = !empty($step['has_mail']);
            $hasPreparedDoc = !empty($step['document_id']);
            $offerHelper = in_array($type, ['task', 'meeting', 'document', 'present', 'share', 'ask'], true)
                || ($type === 'approval' && $hasMail);

            return [
                'current_step_to_do_now' => $label,
                'current_step_kind' => $type,
                'current_step_instructions' => trim((string) ($node['config']['message'] ?? $node['config']['description'] ?? '')),
                'after_this_step_completes' => $this->steps->nextStepLabel($run, $nodeId),
                'assigned_to_user' => $assignedToUser,
                'assigned_to' => !$assignedToUser ? trim((string) ($step['assignee_name'] ?? '')) : '',
                'has_prepared_document' => $hasPreparedDoc,
                'has_mail_draft' => $hasMail,
                'candidate_names' => $type === 'designate' ? array_map(static fn (array $c): string => (string) $c['name'], $candidates) : [],
                'offer_helper' => $offerHelper,
                'known_answers' => $knownAnswers,
            ];
        };

        $buildHumanStepFollowUps = function (
            string $nodeId,
            array $node,
            array $step,
            string $taskId,
            ?string $helperLabel = null,
            ?string $helperPrompt = null,
            ?array $composed = null,
        ) use ($run, $edges, $launcher, $folderName, $folderId): array {
            // Said ahead (18/12): the hand-off found the person's decision in the conversation.
            $confirm = ($composed['confirm'] ?? false) === true;
            $type = (string) ($node['type'] ?? '');
            $stepLabel = trim((string) ($node['label'] ?? ''));
            $runId = (string) $run['id'];
            $openTaskItem = fn (bool $primary): array => [
                'id' => 'fu-task-' . substr(sha1($taskId), 0, 6),
                'label' => $this->steps->localized($launcher, static fn (): string => p__('button', 'Open task')),
                'kind' => 'open_task',
                'task_id' => $taskId,
                'folder_id' => $folderId,
                'primary' => $primary,
            ];

            if ($type === 'designate') {
                $candidates = array_values(array_filter(
                    (array) ($step['candidates'] ?? []),
                    static fn (mixed $c): bool => is_array($c) && trim((string) ($c['id'] ?? '')) !== '' && trim((string) ($c['name'] ?? '')) !== '',
                ));
                if ($candidates !== [] && count($candidates) <= 4) {
                    $items = [];
                    foreach ($candidates as $idx => $cand) {
                        $items[] = [
                            'id' => 'fu-desig-' . substr(sha1($nodeId . ':' . $cand['id']), 0, 6),
                            'label' => trim((string) $cand['name']),
                            'kind' => 'process_designate',
                            'run_id' => $runId,
                            'node_id' => $nodeId,
                            'person_id' => (string) $cand['id'],
                            'folder_id' => $folderId,
                            'primary' => $idx === 0,
                        ];
                    }

                    return $items;
                }

                return [$openTaskItem(true)];
            }

            if ($type === 'client') {
                $canRefuse = false;
                foreach ($edges as $edge) {
                    if (($edge['from'] ?? '') === $nodeId && ($edge['port'] ?? '') === 'refused') {
                        $canRefuse = true;
                        break;
                    }
                }
                $items = [
                    [
                        'id' => 'fu-cli-yes-' . substr(sha1($nodeId), 0, 6),
                        'label' => $this->steps->localized(
                            $launcher,
                            static fn (): string => p__('button', 'Answer: yes')
                        ),
                        'kind' => 'process_client',
                        'run_id' => $runId,
                        'node_id' => $nodeId,
                        'answer' => 'yes',
                        'folder_id' => $folderId,
                        'primary' => true,
                    ],
                    [
                        'id' => 'fu-cli-chg-' . substr(sha1($nodeId), 0, 6),
                        'label' => $this->steps->localized(
                            $launcher,
                            static fn (): string => p__('button', 'Answer: changes asked')
                        ),
                        'kind' => 'process_client',
                        'run_id' => $runId,
                        'node_id' => $nodeId,
                        'answer' => 'no',
                        'folder_id' => $folderId,
                        'primary' => false,
                    ],
                ];
                if ($canRefuse) {
                    $items[] = [
                        'id' => 'fu-cli-no-' . substr(sha1($nodeId), 0, 6),
                        'label' => $this->steps->localized(
                            $launcher,
                            static fn (): string => p__('button', 'Answer: no')
                        ),
                        'kind' => 'process_client',
                        'run_id' => $runId,
                        'node_id' => $nodeId,
                        'answer' => 'refused',
                        'folder_id' => $folderId,
                        'primary' => false,
                    ];
                }
                $items[] = $openTaskItem(false);

                return $items;
            }

            if ($type === 'approval' && empty($step['has_mail'])) {
                return [
                    [
                        'id' => 'fu-approve-' . substr(sha1($nodeId), 0, 6),
                        'label' => $this->steps->localized($launcher, static fn (): string => p__('button', 'Allow')),
                        'kind' => 'process_approve',
                        'run_id' => $runId,
                        'node_id' => $nodeId,
                        'folder_id' => $folderId,
                        'primary' => true,
                    ],
                    $openTaskItem(false),
                ];
            }

            $resolvedLabel = ($helperLabel !== null && trim($helperLabel) !== '')
                ? trim($helperLabel)
                : $this->steps->localized($launcher, static fn (): string => __('Prepare this step with Portia'));
            $resolvedPrompt = ($helperPrompt !== null && trim($helperPrompt) !== '')
                ? trim($helperPrompt)
                : $this->steps->localized($launcher, static fn (): string => __(
                    'Help me prepare the step “:step” for :project based on the folder and the latest report.',
                    [':step' => $stepLabel, ':project' => $folderName],
                ));
            $helperItem = [
                'id' => 'fu-prep-' . substr(sha1($taskId . ':prep'), 0, 6),
                'label' => $resolvedLabel,
                'kind' => 'prompt',
                'prompt' => $resolvedPrompt,
                'primary' => $confirm,
            ];

            if ($type === 'document' && !empty($step['document_id'])) {
                return [
                    [
                        'id' => 'fu-doc-' . substr(sha1((string) $step['document_id']), 0, 6),
                        'label' => $this->steps->localized($launcher, static fn (): string => p__('button', 'Open the document')),
                        'kind' => 'link',
                        'href' => '/app/editor/' . (string) $step['document_id'],
                        'external' => false,
                        'primary' => true,
                    ],
                    $openTaskItem(false),
                    $helperItem,
                ];
            }

            // Said ahead (18/12): the person's own decision, to confirm in one click, comes first.
            return $confirm ? [$helperItem, $openTaskItem(false)] : [$openTaskItem(true), $helperItem];
        };

        $lastStep = [];
        foreach ($newlyCompleted as $entry) {
            $doneId = is_array($entry) ? (string) ($entry['node'] ?? '') : '';
            if (($steps[$doneId]['status'] ?? '') === 'done' && is_array($nodes[$doneId] ?? null)) {
                $lastStep = ['last_step' => [
                    'label' => trim((string) (ProcessSteps::filled($nodes[$doneId], $answers)['label'] ?? '')),
                    'ended' => $this->steps->ending($nodes[$doneId], $steps[$doneId]),
                    'answer' => (string) ($entry['port'] ?? ''),
                ]];
            }
        }

        // 1. Chronological log of automatic silent steps & freshly completed Agent steps from THIS advance.
        $bundledHumanNode = null;
        foreach ($newlyCompleted as $entry) {
            if (!is_array($entry) || empty($entry['node'])) {
                continue;
            }
            $doneId = (string) $entry['node'];
            $port = (string) ($entry['port'] ?? '');
            $doneStep = $steps[$doneId] ?? null;
            $doneRawNode = $nodes[$doneId] ?? null;
            if (!is_array($doneStep) || !is_array($doneRawNode) || ($doneStep['status'] ?? '') !== 'done') {
                continue;
            }
            $doneKey = 'done:' . $doneId . ':' . self::stepOccurrence($doneStep);
            if (isset($known[$doneKey])) {
                continue;
            }
            $doneNode = ProcessSteps::filled($doneRawNode, $answers);
            $doneType = (string) ($doneNode['type'] ?? '');

            // Silent automatic steps (folder creation, condition checks, automatic actions, move/notify)
            // appear as whisper-quiet WhatsApp timeline event pills in exact chronological order.
            $autoLine = $this->steps->autoStepTimelineSummary($doneNode, $doneStep, $port, $launcher);
            if ($autoLine === null && $doneType === 'document' && empty($doneStep['document_id'])) {
                $doneTaskId = $resolveTaskId($doneStep);
                if ($doneTaskId === '' || !isset($known['userdone:' . $doneId . ':' . $doneTaskId])) {
                    $docLabel = trim((string) ($doneNode['label'] ?? ''));
                    if ($docLabel !== '') {
                        $autoLine = $docLabel;
                    }
                }
            }
            if ($autoLine !== null && trim($autoLine) !== '') {
                $mark($doneKey);
                try {
                    $this->threads->timelineEvent($conversationId, $autoLine, 'ti-check');
                } catch (Throwable $error) {
                    error_log('process timeline event ' . $run['id'] . ': ' . $error->getMessage());
                }
                continue;
            }

            // Freshly completed Agent step: the Agent itself speaks directly in the WhatsApp thread
            // with a natural colleague message + localized Claude Artifact deliverable card!
            if ($doneType === 'agent' && !empty($doneStep['mission_id'])) {
                $mark($doneKey);
                // Its own card already holds its answer and its files (audit 22/12): signed a second time,
                // the Agent gave two opinions and every document came twice.
                // What follows is said once, by Portia, below.
                $report = $this->steps->missionReport($workspaceId, (string) $doneStep['mission_id'], $launcher);
                if (isset($known['agent:' . $doneStep['mission_id']])) {
                    $lastStep += array_filter(['report_summary' => $report['summary'] ?? '']);
                    continue;
                }
                if ($report !== null) {
                    $agentSpeaker = ['name' => $report['agent_name'], 'role' => 'agent'];
                    $parts = [];
                    if ($report['summary'] !== '') {
                        $parts[] = $report['summary'];
                    }
                    $agentFollowUps = [];
                    $bundledContext = [];
                    $bundledTaskInfo = null;
                    $bundledChoice = null;

                    foreach ($steps as $nextId => $nextStep) {
                        if (!is_array($nextStep) || ($nextStep['status'] ?? '') !== 'active') {
                            continue;
                        }
                        $nextActiveKey = 'active:' . $nextId . ':' . self::stepOccurrence($nextStep);
                        if (isset($known[$nextActiveKey])) {
                            continue;
                        }
                        $nextRawNode = $nodes[$nextId] ?? null;
                        if (!is_array($nextRawNode)) {
                            continue;
                        }
                        $nextNode = ProcessSteps::filled($nextRawNode, $answers);
                        $nextType = (string) ($nextNode['type'] ?? '');
                        $nextLabel = trim((string) ($nextNode['label'] ?? ''));
                        if ($nextLabel === '') {
                            continue;
                        }
                        if ($nextType === 'choice') {
                            $mark($nextActiveKey);
                            $bundledHumanNode = (string) $nextId;
                            $parts[] = $this->steps->localized($launcher, static fn (): string => __(
                                'Your turn: “:step”',
                                [':step' => $nextLabel],
                            ));
                            $bundledChoice = [(string) $nextId, $nextNode];
                            $bundledContext = [
                                'next_human_step_type' => 'choice',
                                'next_human_step_label' => $nextLabel,
                                'options' => array_values(array_filter(array_map('strval', (array) ($nextNode['config']['options'] ?? [])))),
                                'known_answers' => $knownAnswers,
                            ];
                            break;
                        }
                        $nextTaskId = $resolveTaskId($nextStep);
                        if (in_array($nextType, ['task', 'approval', 'designate', 'ask', 'share', 'present', 'document', 'meeting', 'client'], true) && $nextTaskId !== '') {
                            $mark($nextActiveKey);
                            $bundledHumanNode = (string) $nextId;
                            $parts[] = $this->steps->buildThreadHandoffText($run, $nextRawNode, $taskFolder, $launcher);
                            $bundledTaskInfo = [
                                'node_id' => (string) $nextId,
                                'node' => $nextNode,
                                'step' => $nextStep,
                                'task_id' => $nextTaskId,
                            ];
                            $bundledContext = $buildHumanStepContext((string) $nextId, $nextNode, $nextStep);
                            break;
                        }
                    }

                    $composed = $this->threads->composeColleagueHandoff($conversationId, [
                        'event' => 'agent_done',
                        'speaker' => $report['agent_name'],
                        'project' => $folderName,
                        'process' => $runName,
                        'report_title' => $report['title'],
                        'report_summary' => $report['summary'],
                    ] + $bundledContext, $launcher);

                    if ($bundledChoice !== null) {
                        [$choiceId, $choiceNode] = $bundledChoice;
                        $agentFollowUps = $buildChoiceFollowUps(
                            $choiceId,
                            $choiceNode,
                            (string) $run['id'],
                            $folderId,
                            $composed
                        );
                    }
                    if ($bundledTaskInfo !== null) {
                        $agentFollowUps = $buildHumanStepFollowUps(
                            $bundledTaskInfo['node_id'],
                            $bundledTaskInfo['node'],
                            $bundledTaskInfo['step'],
                            $bundledTaskInfo['task_id'],
                            $composed['helper_label'] ?? null,
                            $composed['helper_prompt'] ?? null,
                            $composed,
                        );
                    }

                    $messagesToPost[] = [
                        'text' => $composed['message'] ?? implode("\n\n", $parts),
                        'followUps' => $agentFollowUps,
                        'deliverables' => $report['deliverables'],
                        'speaker' => $agentSpeaker,
                    ];
                }
            }
        }

        // 2. Process completion, blocked Agent inquiries, or newly active human steps.
        if ($previousStatus !== 'done' && $run['status'] === 'done' && !isset($known['done'])) {
            $mark('done');
            $ticked = [];
            foreach ($steps as $nodeId => $step) {
                $done = is_array($step) && ($step['status'] ?? '') === 'done' && is_array($nodes[$nodeId] ?? null);
                if ($done && $this->steps->ending($nodes[$nodeId], $step) === 'ticked') {
                    $ticked[] = trim((string) (ProcessSteps::filled($nodes[$nodeId], $answers)['label'] ?? ''));
                }
            }
            $composed = $this->threads->composeColleagueHandoff($conversationId, [
                'event' => 'process_done',
                'speaker' => 'Portia',
                'project' => $folderName,
                'process' => $runName,
                'steps_only_ticked' => $ticked,
            ] + $lastStep, $launcher);
            $fallback = $this->steps->localized($launcher, static fn (): string => __(
                'The process “:name” is finished. What was put in it is in :folder.',
                [':name' => $runName, ':folder' => $folderName],
            ));
            $messagesToPost[] = [
                'text' => $composed['message'] ?? $fallback,
                'followUps' => [[
                    'id' => 'fu-folder-' . substr(sha1($folderId), 0, 6),
                    'label' => $this->steps->localized($launcher, static fn (): string => __('Open folder')),
                    'kind' => 'link',
                    'href' => '/app/work-folders/' . $folderId,
                    'external' => false,
                    'primary' => true,
                ]],
                'deliverables' => [],
                'speaker' => null,
            ];
        } else {
            foreach ($steps as $nodeId => $step) {
                if (!is_array($step)) {
                    continue;
                }
                $st = (string) ($step['status'] ?? '');
                $rawNode = $nodes[$nodeId] ?? null;
                if (!is_array($rawNode)) {
                    continue;
                }
                $node = ProcessSteps::filled($rawNode, $answers);
                $label = trim((string) ($node['label'] ?? ''));
                $type = (string) ($node['type'] ?? '');
                if ($label === '') {
                    continue;
                }

                $occ = self::stepOccurrence($step);
                if ($st === 'blocked') {
                    $detail = trim((string) ($step['reason_detail'] ?? ''));
                    $key = 'blocked:' . $nodeId . ':' . $occ . ':' . substr(sha1($detail), 0, 8);
                    if (!isset($known[$key])) {
                        $mark($key);
                        if ($detail !== '') {
                            $agentName = $type === 'agent'
                                ? $this->steps->agentNameFor($node, $step, $workspaceId)
                                : 'Portia';
                            $agentSpeaker = $type === 'agent'
                                ? ['name' => $agentName, 'role' => 'agent']
                                : null;
                            $composed = $this->threads->composeColleagueHandoff($conversationId, [
                                'event' => 'blocked',
                                'speaker' => $agentName,
                                'project' => $folderName,
                                'process' => $runName,
                                'step_label' => $label,
                                'detail' => $detail,
                            ], $launcher);
                            $fallback = $this->steps->localized($launcher, static fn (): string => __(
                                '“:step” needs your input: :detail — You can reply right here (or drop a file in :folder), and I will restart the step.',
                                [':step' => $label, ':detail' => $detail, ':folder' => $folderName],
                            ));
                            $messagesToPost[] = [
                                'text' => $composed['message'] ?? $fallback,
                                'followUps' => [
                                    [
                                        'id' => 'fu-reply-' . substr(sha1($nodeId), 0, 6),
                                        'label' => $this->steps->localized($launcher, static fn (): string => p__('button', 'Reply here')),
                                        'kind' => 'reply',
                                        'primary' => true,
                                    ],
                                    [
                                        'id' => 'fu-retry-' . substr(sha1($nodeId), 0, 6),
                                        'label' => $this->steps->localized($launcher, static fn (): string => p__('button', 'Try again')),
                                        'kind' => 'process_adapt',
                                        'action' => 'retry',
                                        'run_id' => (string) $run['id'],
                                        'node_id' => (string) $nodeId,
                                        'folder_id' => $folderId,
                                        'primary' => false,
                                    ],
                                    [
                                        'id' => 'fu-folder-' . substr(sha1($folderId), 0, 6),
                                        'label' => $this->steps->localized($launcher, static fn (): string => __('Open folder')),
                                        'kind' => 'link',
                                        'href' => '/app/work-folders/' . $folderId,
                                        'external' => false,
                                        'primary' => false,
                                    ],
                                ],
                                'deliverables' => [],
                                'speaker' => $agentSpeaker,
                            ];
                        }
                    }
                } elseif ($st === 'active' && (string) $nodeId !== $bundledHumanNode) {
                    $key = 'active:' . $nodeId . ':' . $occ;
                    if (!isset($known[$key])) {
                        $mark($key);
                        if ($type === 'agent') {
                            // Never spam a filler "step started" note between the user's input and
                            // the Agent's real reply — the bottom evolution strip already shows live status.
                            continue;
                        }
                        if ($type === 'choice') {
                            $options = array_values(array_filter(
                                array_map('strval', (array) ($node['config']['options'] ?? [])),
                                static fn (string $o): bool => trim($o) !== '',
                            ));
                            $composed = $this->threads->composeColleagueHandoff($conversationId, [
                                'event' => 'choice',
                                'speaker' => 'Portia',
                                'project' => $folderName,
                                'process' => $runName,
                                'step_label' => $label,
                                'options' => $options,
                                'known_answers' => $knownAnswers,
                            ] + $lastStep, $launcher);
                            $fallback = $this->steps->localized($launcher, static fn (): string => __(
                                'Your turn: “:step”',
                                [':step' => $label],
                            ));
                            $messagesToPost[] = [
                                'text' => $composed['message'] ?? $fallback,
                                'followUps' => $buildChoiceFollowUps(
                                    (string) $nodeId,
                                    $node,
                                    (string) $run['id'],
                                    $folderId,
                                    $composed
                                ),
                                'deliverables' => [],
                                'speaker' => null,
                            ];
                        } elseif (in_array($type, ['task', 'approval', 'designate', 'ask', 'share', 'present', 'document', 'meeting', 'client'], true) && ($stepTaskId = $resolveTaskId($step)) !== '') {
                            $composed = $this->threads->composeColleagueHandoff($conversationId, [
                                'event' => 'human_task',
                                'speaker' => 'Portia',
                                'project' => $folderName,
                                'process' => $runName,
                            ] + $buildHumanStepContext((string) $nodeId, $node, $step) + $lastStep, $launcher);
                            $fallback = $this->steps->buildThreadHandoffText($run, $rawNode, $taskFolder, $launcher);
                            $messagesToPost[] = [
                                'text' => $composed['message'] ?? $fallback,
                                'followUps' => $buildHumanStepFollowUps(
                                    (string) $nodeId,
                                    $node,
                                    $step,
                                    $stepTaskId,
                                    $composed['helper_label'] ?? null,
                                    $composed['helper_prompt'] ?? null,
                                    $composed,
                                ),
                                'deliverables' => [],
                                'speaker' => null,
                            ];
                        }
                    }
                }
            }
        }

        foreach (array_slice($messagesToPost, 0, 3) as $msg) {
            try {
                $this->threads->note(
                    $conversationId,
                    $msg['text'],
                    $msg['followUps'],
                    $msg['deliverables'],
                    $msg['speaker'],
                );
            } catch (Throwable $error) {
                error_log('process thread handoff ' . $run['id'] . ': ' . $error->getMessage());
            }
        }

        $run['payload']['thread_announced'] = array_slice($announced, -120);

        return $run;
    }

    /**
     * The option of a choice the run's answers already give (« Projet créa », said at launch), by its words. A bare
     * yes or no says nothing: it may answer another question.
     *
     * @param list<string> $options
     */
    private static function answeredOption(array $options, array $answers): ?int
    {
        $given = array_diff(
            array_map(
                static fn (mixed $value): string => ProcessTags::plain((string) $value),
                array_column($answers, 'value')
            ),
            ['', 'oui', 'non', 'yes', 'no'],
        );
        $matching = array_keys(array_intersect(array_map(ProcessTags::plain(...), $options), $given));

        return count($matching) === 1 ? $matching[0] : null;
    }

    /** Resolves a step's human-readable label with launch answers interpolated. */
    private static function filledNodeLabel(array $run, string $nodeId): string
    {
        $raw = $run['payload']['nodes'][$nodeId] ?? null;
        if (!is_array($raw)) {
            return '';
        }
        $filled = ProcessSteps::filled($raw, (array) ($run['payload']['answers'] ?? []));

        return trim((string) ($filled['label'] ?? ''));
    }

    /** Logs a user's chronological validation in the process WhatsApp thread, quoting the step. */
    private function recordUserAction(array $run, string $nodeId, UserEntity $actor, string $text): void
    {
        $conversationId = (string) ($run['payload']['conversation_id'] ?? '');
        if ($conversationId === '' || $this->saidInChat($run) || $this->threads === null) {
            return;
        }
        try {
            $quote = self::filledNodeLabel($run, $nodeId);
            $this->threads->userValidation($conversationId, $actor, $text, $quote !== '' ? $quote : null);
        } catch (Throwable $error) {
            error_log('process user action ' . $run['id'] . ': ' . $error->getMessage());
        }
    }

    /** Logs a quiet chronological WhatsApp timeline event (skip, reassign, stop, etc.). */
    private function recordTimeline(array $run, string $text, string $icon = 'ti-check'): void
    {
        $conversationId = (string) ($run['payload']['conversation_id'] ?? '');
        if ($conversationId === '' || $this->threads === null) {
            return;
        }
        try {
            $this->threads->timelineEvent($conversationId, $text, $icon);
        } catch (Throwable $error) {
            error_log('process timeline ' . $run['id'] . ': ' . $error->getMessage());
        }
    }

    /** Public validator for launch answers (reused by ProcessWebhookService before creating target projects). */
    public static function validateAnswers(array $questions, array $answers, bool $byHand = true): array
    {
        return self::answered($questions, $answers, $byHand, false);
    }

    /**
     * The answers of the form, checked: each question answered by hand; a process that follows another takes
     * the answers of the same questions, and leaves the others empty.
     *
     * @return list<array{label: string, type: string, value: string}>
     */
    private static function answered(array $questions, array $answers, bool $byHand, bool $launched): array
    {
        $given = [];
        foreach ($answers as $label => $value) {
            $given[self::labelKey((string) $label)] = trim((string) $value);
        }
        $kept = [];
        foreach ($questions as $question) {
            // « Non », « oui », a choice in other case: read as the address reads them (recette 11/12).
            $value = WebhookAnswerMapper::normalizeForQuestion($question, $given[self::labelKey((string) $question['label'])] ?? '');
            $shown = ProcessValues::kept($value);
            $value = $shown['value'];
            $wrong = match ($question['type']) {
                'yesno' => !in_array($value, ['yes', 'no'], true),
                // One of its choices (11/11), as written.
                'choice' => !in_array($value, (array) ($question['options'] ?? []), true),
                // A day (11/11), kept as 2026-11-30.
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1,
                default => $value === '',
            };
            if ($byHand && $wrong) {
                $text = $launched ? 'Answer “:label” to go on.' : 'Answer “:label” to launch the process.';
                $message = function_exists('__')
                    ? __($text, [':label' => $question['label']])
                    : strtr($text, [':label' => $question['label']]);
                throw new ValidationException($message, 'answers');
            }
            $kept[] = $question + $shown;
        }

        return $kept;
    }

    /**
     * A question's label as the key of its answer. From the Chat (recette 11/12), a model wraps a label of several
     * words in backticks and writes either apostrophe: « `Secteur d’activité` » answers « Secteur d'activité ».
     */
    private static function labelKey(string $label): string
    {
        $bare = strtr(trim($label, " \t\n\r`\""), ['’' => "'"]);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $bare)));
    }

    /** Whether this person may launch the process: anyone, or only the positions and members it names. */
    public function mayLaunch(array $process, WorkFolderEntity $folder, UserEntity $person): bool
    {
        $whos = (array) ($process['launched_by'] ?? []);
        $allowed = $whos === [] ? [$person] : $this->steps->people($whos, $folder, $person);

        $allowedIds = array_map(static fn (UserEntity $one): string => (string) $one->getId(), $allowed);

        return in_array((string) $person->getId(), $allowedIds, true);
    }

    /**
     * The conversation where this person follows the run (decision 3 of lot 11, 20/11): whoever launched it, the one it
     * was launched from; anyone else (a step waits for them, they work in the project), one of their own, opened in the
     * run's project with its card the first time and kept for the next. Kept beside the run, never in it: the engine
     * saves the run while it advances.
     */
    public function threadFor(array $run, UserEntity $person): ?string
    {
        $payload = $run['payload'];
        $personId = (string) $person->getId();
        $launched = (string) ($payload['conversation_id'] ?? '');
        if ($personId === (string) ($payload['launcher_id'] ?? '') && $launched !== '') {
            return $launched;
        }
        if ($this->threads === null) {
            return null;
        }
        $key = $run['id'] . ':' . $personId;
        $kept = $this->store->byKey(self::THREAD, (string) $run['workspace_id'], $key);
        $conversationId = (string) ($kept['payload']['conversation_id'] ?? '');
        if ($conversationId !== '' && $this->threads->isOf($conversationId, $person)) {
            return $conversationId;
        }
        $project = $this->folders->ofId(new Id((string) $payload['task_folder_id']));
        $conversationId = $this->threads->open($run['id'], (string) $payload['name'], $project, $person);
        if ($kept === null) {
            $this->store->create(self::THREAD, (string) $run['workspace_id'], $personId, $key, ['conversation_id' => $conversationId], $run['id'], 'done');
        } else {
            $kept['payload']['conversation_id'] = $conversationId;
            $this->store->save($kept);
        }

        return $conversationId;
    }

    /** Before a project is chosen (the Chat's home): whether the process names this person among its launchers. */
    public function mayOffer(array $process, \Workspace\Domain\Entities\WorkspaceEntity $workspace, UserEntity $person): bool
    {
        $whos = (array) ($process['launched_by'] ?? []);

        return $whos === [] || $this->steps->names($whos, $workspace, $person);
    }

    /** At its end, the process named as « then » starts on the same folder, by the same person (07/11). */
    private function follow(array $run, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $then = (string) ($run['payload']['then'] ?? '');
        $chain = (int) ($run['payload']['chain'] ?? 0) + 1;
        if ($then === '' || $chain > self::MAX_CHAIN) {
            return $run;
        }
        try {
            $answers = array_column(array_map(
                static fn (array $answer): array => ['value' => $answer['whole'] ?? $answer['value']] + $answer,
                (array) ($run['payload']['answers'] ?? []),
            ), 'value', 'label');
            // It follows in the same conversation (lot 11.4 of « Projets »).
            $next = $this->launch($then, $folder, $launcher, $chain, $answers, conversationId: (string) ($run['payload']['conversation_id'] ?? ''));
            $run['payload']['followed_by'] = $next['id'];
        } catch (Throwable $error) {
            error_log('process run ' . $run['id'] . ' then: ' . $error->getMessage());
            $run['payload']['followed_by'] = null;
        }

        return $this->store->save($run);
    }

    /** Yes or no on an approval step: by the person it was given to, or whoever launched the run. */
    /** @return null|array{to:string,subject:string,body:string} the mail this approval shows (lot 2, 15/11), if any */
    public function approvalMail(array $run, string $nodeId, UserEntity $user): ?array
    {
        $mail = ((array) $this->waitingTask($run, $nodeId, 'approval', $user)->getMetadata())['process_mail'] ?? null;

        return is_array($mail) ? $mail : null;
    }

    /** @param null|array{to:string,subject:string,body:string} $sent the mail sent with the approval, as sent */
    public function decide(array $run, string $nodeId, UserEntity $user, bool $approve, string $reason, ?array $sent = null): array
    {
        $task = $this->waitingTask($run, $nodeId, 'approval', $user);
        $userId = (string) $user->getId();
        $metadata = (array) $task->getMetadata();
        $task->setMetadata(($sent === null ? [] : [
            'process_mail_sent' => $sent + ['at' => ProcessClock::now()],
        ]) + $metadata
            + ['process_reason' => mb_substr(trim($reason), 0, 1000), 'process_by' => $userId])
            ->setStatus($approve ? WorkFolderTaskStatus::DONE : WorkFolderTaskStatus::CANCELLED);
        $this->tasks->flush();
        // Given to several people (06/11): whoever answered no longer waits on this step.
        $waiting = $run['payload']['steps'][$nodeId]['assignees'] ?? null;
        if (is_array($waiting)) {
            $answered = (string) $task->getAssignee()?->getId();
            $run['payload']['steps'][$nodeId]['assignees'] = array_values(array_diff($waiting, [$answered]));
        }
        // An approval given is a task done, for the routines too (27/10).
        if ($approve) {
            $this->missionEvents?->taskCompleted($task);
        }
        $cleanReason = trim($reason);
        $verdictText = $this->steps->localized($user, static function () use ($approve, $sent, $cleanReason): string {
            if ($approve && $sent !== null) {
                return __('Approved and sent');
            }
            if ($approve) {
                return $cleanReason !== '' ? p__('process', 'Approved') . ' — ' . $cleanReason : p__('process', 'Approved');
            }

            return $cleanReason !== ''
                ? __('Refused: :reason', [':reason' => $cleanReason])
                : p__('process', 'Refused');
        });
        $this->recordUserAction($run, $nodeId, $user, $verdictText);

        return $this->advance($run);
    }

    /** One of the named answers of a choice step (05/11), by the same people as an approval. */
    public function choose(array $run, string $nodeId, UserEntity $user, int $option, string $reason): array
    {
        $task = $this->waitingTask($run, $nodeId, ProcessTemplates::CHOICE, $user);
        if (!isset($run['payload']['nodes'][$nodeId]['config']['options'][$option])) {
            throw new ValidationException(__('This answer is not one of the step’s.'), 'option');
        }
        $optionLabel = trim((string) ($run['payload']['nodes'][$nodeId]['config']['options'][$option] ?? ''));
        $metadata = (array) $task->getMetadata();
        $task->setMetadata($metadata + [
            'process_choice' => $option, 'process_reason' => mb_substr(trim($reason), 0, 1000),
            'process_by' => (string) $user->getId(),
        ])->setStatus(WorkFolderTaskStatus::DONE);
        $this->tasks->flush();
        $this->missionEvents?->taskCompleted($task);

        $cleanReason = trim($reason);
        $choiceText = $cleanReason !== '' ? $optionLabel . ' — ' . $cleanReason : $optionLabel;
        if ($choiceText !== '') {
            $this->recordUserAction($run, $nodeId, $user, $choiceText);
        }

        return $this->advance($run);
    }

    /**
     * A task or meeting step marked done from the conversation (« c'est fait », essai 15/12), by the same people
     * as its task's button: the step's assignee, or whoever launched the run.
     */
    public function complete(array $run, string $nodeId, UserEntity $user): array
    {
        $type = (string) ($run['payload']['nodes'][$nodeId]['type'] ?? '');
        // A document made from a model is there from the start: its task, done, ends the step.
        $fromModel = $type === 'document' && !empty($run['payload']['steps'][$nodeId]['document_id']);
        if (!in_array($type, ['task', 'meeting'], true) && !$fromModel) {
            throw new ValidationException(__('This step no longer waits for an answer.'), 'node');
        }
        $task = $this->waitingTask($run, $nodeId, $type, $user);
        $task->setStatus(WorkFolderTaskStatus::DONE);
        $this->tasks->flush();
        $this->missionEvents?->taskCompleted($task);
        $this->taskChanged($task);

        return $this->get((string) $run['id'], (string) $task->getFolder()->getWorkspace()->getId());
    }

    /**
     * The person a designate step picks (05/11), among the people it offered: from now on the run gives
     * the role's blocks to that person.
     */
    public function designate(array $run, string $nodeId, UserEntity $user, string $personId, string $reason): array
    {
        $task = $this->waitingTask($run, $nodeId, ProcessTemplates::DESIGNATE, $user);
        $metadata = (array) $task->getMetadata();
        $offered = array_column((array) ($metadata['process_candidates'] ?? []), 'id');
        if (!in_array($personId, $offered, true)) {
            throw new ValidationException(__('This person is not one of the step’s.'), 'person');
        }
        $task->setMetadata($metadata + [
            'process_designated' => $personId, 'process_reason' => mb_substr(trim($reason), 0, 1000),
            'process_by' => (string) $user->getId(),
        ])->setStatus(WorkFolderTaskStatus::DONE);
        $this->tasks->flush();
        $this->missionEvents?->taskCompleted($task);
        $role = mb_strtolower((string) $run['payload']['nodes'][$nodeId]['config']['becomes']);
        $run['payload']['roles'][$role] = $personId;
        $pickedName = '';
        foreach ((array) ($metadata['process_candidates'] ?? []) as $cand) {
            if ((string) ($cand['id'] ?? '') === $personId) {
                $pickedName = trim((string) ($cand['name'] ?? ''));
                break;
            }
        }
        if ($pickedName !== '') {
            // Kept on the step, so that the phases say who was picked.
            $run['payload']['steps'][$nodeId]['designated'] = $pickedName;
            $this->recordUserAction($run, $nodeId, $user, $this->steps->localized($user, static fn (): string => __(
                'Assigned to :name',
                [':name' => $pickedName],
            )));
        }

        return $this->advance($run);
    }

    /**
     * « Share out » (11/11): the tasks a person hands to people chosen on the way. They become blocks of this
     * run: one task goes in line, several start together, and what follows waits for all of them.
     *
     * @param list<array<string, mixed>> $rows each a title, a person and, if any, days to do it or a day (« due »,
     *     YYYY-MM-DD) and a brief (« message »)
     * @param bool $wait false: what follows starts now, beside the tasks (essai 17/12: a task for January held the
     *     Agent that could start today); the process ends once all are done either way
     *
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
     */
    public function share(array $run, string $nodeId, UserEntity $user, array $rows, bool $wait = true): array
    {
        $task = $this->waitingTask($run, $nodeId, 'share', $user);
        $offered = array_column((array) ((array) $task->getMetadata())['process_candidates'], 'id');
        $given = $days = [];
        foreach (array_slice($rows, 0, 12) as $row) {
            $title = mb_substr(trim((string) ($row['title'] ?? '')), 0, 120);
            $personId = (string) ($row['person'] ?? '');
            if ($title === '' && $personId === '') {
                continue;
            }
            if ($title === '' || !in_array($personId, $offered, true)) {
                throw new ValidationException(__('Each task needs a name and a person of the step.'), 'tasks');
            }
            $due = trim((string) ($row['due'] ?? ''));
            if ($due !== '') {
                if (
                    preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $due, $day) !== 1
                    || !checkdate((int) $day[2], (int) $day[3], (int) $day[1])
                ) {
                    throw new ValidationException(__('Choose a valid date.'), 'tasks');
                }
                // Noon: the same day whatever the reader's time zone.
                $days['t' . count($given)] = (int) strtotime($due . ' 12:00');
            }
            $given[] = ['label' => $title, 'config' => [
                'who' => ['type' => 'user', 'id' => $personId],
                'due_days' => max(0, min(365, (int) ($row['due_days'] ?? 0))),
                'message' => trim((string) ($row['message'] ?? '')),
            ]];
        }
        if ($given === []) {
            throw new ValidationException(__('Add at least one task to hand out.'), 'tasks');
        }
        $tag = bin2hex(random_bytes(4));
        $several = count($given) > 1;
        $nodes = [['id' => 's', 'type' => 'start']];
        $edges = [];
        if ($several) {
            $nodes[] = ['id' => 'fork', 'type' => ProcessTemplates::TOGETHER];
            $edges[] = ['from' => 's', 'to' => 'fork'];
            $edges[] = ['from' => 'fork', 'to' => 'e', 'port' => 'after'];
        }
        foreach ($given as $index => $one) {
            $nodes[] = ['id' => 't' . $index, 'type' => 'task'] + $one;
            $edges[] = $several
                ? ['from' => 'fork', 'to' => 't' . $index, 'port' => 'next']
                : ['from' => 's', 'to' => 't' . $index];
        }
        if (!$several) {
            $edges[] = ['from' => 't0', 'to' => 'e'];
        }
        $nodes[] = ['id' => 'e', 'type' => 'end'];
        // The new blocks checked as any block drawn, alone between a start and an end.
        $checked = ProcessTemplates::checked(['name' => (string) $run['payload']['name'], 'nodes' => $nodes, 'edges' => $edges]);
        $phase = (string) ($run['payload']['nodes'][$nodeId]['config']['phase'] ?? '');
        $name = static fn (string $nodeId): string => 'shared-' . $tag . '-' . $nodeId;
        $first = $several ? $name('fork') : $name('t0');
        // What followed the block now follows the tasks handed out.
        foreach ($run['payload']['edges'] as $index => $edge) {
            if ($wait && $edge['from'] === $nodeId) {
                $run['payload']['edges'][$index] = $several
                    ? ['from' => $first, 'port' => 'after'] + $edge
                    : ['from' => $first] + $edge;
            }
        }
        $signed = ['by' => self::nameOf($user), 'at' => ProcessClock::now()];
        foreach ($checked['nodes'] as $node) {
            if (in_array($node['type'], ['start', 'end'], true)) {
                continue;
            }
            if (isset($days[$node['id']])) {
                $node['config']['due_on'] = $days[$node['id']];
            }
            $node['id'] = $name((string) $node['id']);
            $node['added'] = $signed;
            if ($phase !== '') {
                $node['config']['phase'] = $phase;
            }
            $run['payload']['nodes'][$node['id']] = $node;
        }
        $run['payload']['edges'][] = ['from' => $nodeId, 'to' => $first, 'port' => 'next'];
        if ($several) {
            foreach (array_keys($given) as $index) {
                $run['payload']['edges'][] = ['from' => $first, 'to' => $name('t' . $index), 'port' => 'next'];
            }
        }
        $run['payload']['steps'][$nodeId]['shared'] = $signed + ['count' => count($given)];
        $task->setStatus(WorkFolderTaskStatus::DONE);
        $this->tasks->flush();
        $this->missionEvents?->taskCompleted($task);
        $sharedTitles = implode(', ', array_map(static fn (array $item): string => (string) $item['label'], $given));
        $this->recordUserAction($run, $nodeId, $user, $this->steps->localized($user, static fn (): string => __(
            'Tasks handed out: :tasks',
            [':tasks' => $sharedTitles],
        )));

        return $this->advance($run);
    }

    /**
     * The client's answer received outside Portia (08/11), by e-mail or on the phone: noted on the step by
     * someone who works in the folder, with what the client said. The step then goes on by « yes » or « no ».
     */
    public function clientAnswered(array $run, string $nodeId, UserEntity $person, string $answer, string $note): array
    {
        $port = in_array($answer, ['yes', 'refused'], true) ? $answer : 'no';
        $ways = array_column(array_filter(
            (array) $run['payload']['edges'],
            static fn (array $edge): bool => ($edge['from'] ?? '') === $nodeId,
        ), 'port');
        // A refusal goes its own way (11/11): noted only when the process draws one.
        if ($port === 'refused' && !in_array('refused', $ways, true)) {
            throw new ValidationException(__('This process has no way written for a refusal.'), 'answer');
        }
        $waiting = $run['status'] === 'active'
            && ($run['payload']['nodes'][$nodeId]['type'] ?? '') === 'client'
            && ($run['payload']['steps'][$nodeId]['status'] ?? '') === 'active';
        if (!$waiting) {
            throw new ValidationException(__('This step no longer waits for an answer.'), 'node');
        }
        $run['payload']['steps'][$nodeId]['answer'] = [
            'port' => $port, 'note' => mb_substr(trim($note), 0, 1000),
            'by' => trim(
                $person->getFirstName()->value . ' ' . $person->getLastName()->value,
            ), 'at' => ProcessClock::now(),
        ];
        $step = $run['payload']['steps'][$nodeId];
        $cleanNote = trim($note);
        $clientText = $this->steps->localized($person, static function () use ($port, $cleanNote): string {
            $base = match ($port) {
                'yes' => p__('button', 'Answer: yes'),
                'refused' => p__('button', 'Answer: no'),
                default => p__('button', 'Answer: changes asked'),
            };

            return $cleanNote !== '' ? $base . ' — ' . $cleanNote : $base;
        });
        $this->recordUserAction($run, $nodeId, $person, $clientText);
        $run = $this->advance($run);
        $this->closeTasks((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])), WorkFolderTaskStatus::DONE);

        return $run;
    }

    /**
     * A presentation delivered live in a meeting (08/12): recorded with its date and an optional note from
     * the « Present » step's task, finishing the step without requiring an e-mail review request.
     */
    public function presentedLive(array $run, string $nodeId, UserEntity $person, string $date, string $note): array
    {
        $task = $this->waitingTask($run, $nodeId, 'present', $person);
        // Never today by default (essai 17/12): a meeting of January was kept as held the day it was typed.
        $day = trim($date);
        if (
            preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $part) !== 1
            || !checkdate((int) $part[2], (int) $part[3], (int) $part[1])
        ) {
            throw new ValidationException(__('Enter a valid presentation date.'), 'date');
        }
        // One day of margin: it may already be tomorrow where the person is.
        if ($day > date('Y-m-d', ProcessClock::now() + 86400)) {
            throw new ValidationException(__('This meeting is still to come: the step waits until it has been held.'), 'date');
        }
        $presented = [
            'mode' => 'live',
            'date' => $day,
            'note' => mb_substr(trim($note), 0, 1000),
            'by' => self::nameOf($person),
            'at' => ProcessClock::now(),
        ];
        $metadata = (array) $task->getMetadata();
        $task->setMetadata($metadata + ['process_presented' => $presented, 'process_by' => (string) $person->getId()])
            ->setStatus(WorkFolderTaskStatus::DONE);
        $this->tasks->flush();
        $this->missionEvents?->taskCompleted($task);
        $run['payload']['steps'][$nodeId]['presented'] = $presented;
        $step = $run['payload']['steps'][$nodeId];
        $cleanNote = trim($note);
        $displayDay = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $d) === 1
            ? "{$d[3]}/{$d[2]}/{$d[1]}"
            : $day;
        $presentText = $this->steps->localized($person, static fn (): string => __(
            'Presented in a meeting (:date)',
            [':date' => $displayDay],
        )) . ($cleanNote !== '' ? ' — ' . $cleanNote : '');
        $this->recordUserAction($run, $nodeId, $person, $presentText);
        $run = $this->advance($run);
        $this->closeTasks((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])), WorkFolderTaskStatus::DONE);

        return $run;
    }

    /**
     * The answers of an « Ask » step (08/11): kept with those of the start, a question answered again
     * replaced; its task done, the process goes on with them.
     *
     * @param array<string, mixed> $values
     */
    public function fill(array $run, string $nodeId, UserEntity $person, array $values): array
    {
        $step = $run['payload']['steps'][$nodeId] ?? [];
        $node = $run['payload']['nodes'][$nodeId] ?? [];
        if ($run['status'] !== 'active' || ($node['type'] ?? '') !== 'ask' || ($step['status'] ?? '') !== 'active') {
            throw new ValidationException(__('This step no longer waits for an answer.'), 'node');
        }
        $givenAnswers = self::answered((array) $node['config']['questions'], $values, true, true);
        $run['payload']['answers'] = ProcessValues::merged(
            (array) ($run['payload']['answers'] ?? []),
            $givenAnswers,
            $nodeId,
            ProcessValues::scope($node),
        );
        $run['payload']['steps'][$nodeId]['filled'] = ['by' => self::nameOf($person), 'at' => ProcessClock::now()];
        $answerLines = array_values(array_filter(array_map(
            static fn (array $a): string => trim((string) ($a['value'] ?? '')) !== ''
                ? trim((string) ($a['label'] ?? '')) . ' : ' . trim((string) ($a['value'] ?? ''))
                : '',
            $givenAnswers,
        )));
        if ($answerLines !== []) {
            $this->recordUserAction($run, $nodeId, $person, implode(' · ', $answerLines));
        }
        $run = $this->advance($run);
        $this->closeTasks((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])), WorkFolderTaskStatus::DONE);

        return $run;
    }

    /** An optional step skipped by hand (08/11): its tasks closed, the process goes on. */
    public function skip(array $run, string $nodeId, UserEntity $person): array
    {
        $step = $run['payload']['steps'][$nodeId] ?? [];
        if (
            $run['status'] !== 'active' || ($step['status'] ?? '') !== 'active'
            || empty($run['payload']['nodes'][$nodeId]['config']['optional'])
        ) {
            throw new ValidationException(__('This step can no longer be skipped.'), 'node');
        }
        $run['payload']['steps'][$nodeId]['skipped'] = ['by' => self::nameOf($person), 'at' => ProcessClock::now()];
        $stepLabel = self::filledNodeLabel($run, $nodeId);
        if ($stepLabel !== '') {
            $this->recordTimeline($run, $this->steps->localized($person, static fn (): string => __(
                'Step “:step” skipped',
                [':step' => $stepLabel],
            )), 'ti-player-skip-forward');
        }
        $run = $this->advance($run);
        $this->closeTasks((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])));

        return $run;
    }

    /**
     * A stopped step (verrou 6, 08/12): tried again from scratch, or passed so the process goes on its usual
     * way. Cancelling the whole process was the only way out before.
     */
    public function unblock(array $run, string $nodeId, UserEntity $person, bool $retry, bool $silentChatStart = false): array
    {
        $step = $run['payload']['steps'][$nodeId] ?? [];
        if ($run['status'] !== 'blocked' || ($step['status'] ?? '') !== 'blocked') {
            throw new ValidationException(__('This step is no longer stopped.'), 'node');
        }
        [$folder, $taskFolder, $launcher] = $this->context($run);
        $run['status'] = 'active';
        $by = ['by' => self::nameOf($person), 'at' => ProcessClock::now()];
        $run['payload']['history'][] = ['node' => $nodeId, 'port' => $retry ? 'retried' : 'passed'] + $by;
        if (!empty($step['access_task_id'])) {
            $this->closeTasks([(string) $step['access_task_id']], WorkFolderTaskStatus::DONE);
        }
        unset($run['payload']['steps'][$nodeId]['missing_access'], $run['payload']['steps'][$nodeId]['access_task_id']);
        if ($retry) {
            $this->closeTasks((array) ($step['incident_task_ids'] ?? []), WorkFolderTaskStatus::DONE);
            $run = $this->activate($run, $nodeId, $folder, $taskFolder, $launcher);
            if ($silentChatStart) {
                $announced = array_values(array_filter((array) ($run['payload']['thread_announced'] ?? []), 'is_string'));
                $activeKey = 'active:' . $nodeId . ':' . self::stepOccurrence((array) ($run['payload']['steps'][$nodeId] ?? []));
                if (!in_array($activeKey, $announced, true)) {
                    $announced[] = $activeKey;
                    $run['payload']['thread_announced'] = array_slice($announced, -120);
                }
            }
        } else {
            $run['payload']['steps'][$nodeId]['status'] = 'active';
            $run['payload']['steps'][$nodeId]['skipped'] = $by;
            $this->closeTasks((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])));
            $this->closeTasks((array) ($step['incident_task_ids'] ?? []), WorkFolderTaskStatus::DONE);
            $stepLabel = self::filledNodeLabel($run, $nodeId);
            if ($stepLabel !== '') {
                $this->recordTimeline($run, $this->steps->localized($person, static fn (): string => __(
                    'Step “:step” skipped',
                    [':step' => $stepLabel],
                )), 'ti-player-skip-forward');
            }
        }

        return $this->advance($run);
    }

    /**
     * A stopped action (28/12) goes back to the step its missing value comes from; the steps between the two are done
     * again on the way. The stopped one is set aside until then.
     */
    public function resumeFrom(array $run, string $nodeId, UserEntity $person): array
    {
        $step = $this->stoppedAction($run, $nodeId);
        $from = (string) ($step['stop']['from'] ?? '');
        if (!isset($run['payload']['steps'][$from])) {
            throw new ValidationException(__('No earlier step gives this value. Fill it in, or try again.'), 'node');
        }
        if (in_array('active', array_column($run['payload']['steps'], 'status'), true)) {
            throw new ValidationException(__('Other steps are still under way. Wait for them to end.'), 'node');
        }
        [$folder, $taskFolder, $launcher] = $this->context($run);
        $run['status'] = 'active';
        $run['payload']['history'][] = [
            'node' => $nodeId, 'port' => 'resumed', 'from' => $from,
            'by' => self::nameOf($person), 'at' => ProcessClock::now(),
        ];
        $run['payload']['steps'][$nodeId] = [
            'status' => 'skipped',
            'ended_at' => ProcessClock::now(),
            'count' => (int) ($step['count'] ?? 1),
        ];
        $this->closeTasks((array) ($step['incident_task_ids'] ?? []), WorkFolderTaskStatus::DONE);

        return $this->advance($this->activate($run, $from, $folder, $taskFolder, $launcher));
    }

    /** The missing value of a stopped action, written by a person (28/12), then the action tried again. */
    public function giveValue(array $run, string $nodeId, UserEntity $person, string $value): array
    {
        $step = $this->stoppedAction($run, $nodeId);
        $name = (string) ($step['stop']['name'] ?? '');
        if ($name === '') {
            throw new ValidationException(__('Correct this field in the process, then launch it again.'), 'node');
        }
        $answers = (array) ($run['payload']['answers'] ?? []);
        $question = ['label' => $name, 'type' => 'text'];
        foreach ($answers as $answer) {
            if (ProcessTags::key((string) $answer['label']) === ProcessTags::key($name)) {
                $question = array_intersect_key($answer, ['label' => 1, 'type' => 1, 'options' => 1]);
            }
        }
        $given = self::answered([$question], [$question['label'] => $value], true, true);
        $scope = ProcessValues::scope($run['payload']['nodes'][$nodeId]);
        $run['payload']['answers'] = ProcessValues::merged($answers, $given, '', $scope);
        $run['payload']['history'][] = [
            'node' => $nodeId, 'port' => 'given', 'name' => $name,
            'by' => self::nameOf($person), 'at' => ProcessClock::now(),
        ];

        return $this->unblock($run, $nodeId, $person, true);
    }

    /** @return array<string,mixed> the step of an action stopped for one of its values */
    private function stoppedAction(array $run, string $nodeId): array
    {
        $step = $run['payload']['steps'][$nodeId] ?? [];
        if ($run['status'] !== 'blocked' || ($step['status'] ?? '') !== 'blocked' || !isset($step['stop'])) {
            throw new ValidationException(__('This step is no longer stopped.'), 'node');
        }

        return $step;
    }

    /**
     * Shares the project folder with the holder(s) who lacked access to it, then unblocks a stopped step
     * or adds the newly granted holder(s) onto an active step's task.
     *
     * @param list<string> $userIds
     */
    public function grantAccess(array $run, string $nodeId, UserEntity $actor, array $userIds = []): array
    {
        $step = $run['payload']['steps'][$nodeId] ?? [];
        if (!in_array($step['status'] ?? '', ['active', 'blocked'], true)) {
            throw new ValidationException(__('This step can no longer be updated.'), 'node');
        }
        $missing = (array) ($step['missing_access'] ?? []);
        [$folder, $taskFolder, $launcher] = $this->context($run);
        // One click settles the run: the holders of the steps still to come get the project too,
        // so the launcher is not interrupted once per person and per step (recette 11/12).
        $ids = array_values(array_unique(array_filter(
            [
                ...($userIds !== [] ? $userIds : array_column($missing, 'id')),
                ...array_column($this->missingAhead($run, $taskFolder, $launcher), 'id'),
            ],
            static fn (mixed $id): bool => is_string($id) && trim($id) !== '',
        )));
        if ($ids === []) {
            throw new ValidationException(__('Nobody needs project access for this step.'), 'node');
        }
        $granted = [];
        foreach ($ids as $memberId) {
            try {
                $member = $this->users->ofId(new Id($memberId));
            } catch (Throwable) {
                continue;
            }
            $this->steps->grantFolderAccess($actor, $folder, $member);
            if ((string) $taskFolder->getId() !== (string) $folder->getId()) {
                $this->steps->grantFolderAccess($actor, $taskFolder, $member);
            }
            $granted[] = $member;
        }
        if ($granted === []) {
            throw new ValidationException(__('Nobody needs project access for this step.'), 'node');
        }
        $grantedIds = array_map(static fn (UserEntity $person): string => (string) $person->getId(), $granted);
        $remaining = array_values(array_filter(
            $missing,
            static fn (array $one): bool => !in_array((string) ($one['id'] ?? ''), $grantedIds, true),
        ));
        if (!empty($step['access_task_id']) && $remaining === []) {
            $this->closeTasks([(string) $step['access_task_id']], WorkFolderTaskStatus::DONE);
            unset($run['payload']['steps'][$nodeId]['access_task_id']);
        }
        if ($remaining === []) {
            unset($run['payload']['steps'][$nodeId]['missing_access']);
        } else {
            $run['payload']['steps'][$nodeId]['missing_access'] = $remaining;
        }
        $run['payload']['history'][] = [
            'node' => $nodeId, 'port' => 'access_granted', 'by' => self::nameOf($actor), 'at' => ProcessClock::now(),
        ];
        if ($step['status'] === 'blocked') {
            $run = $this->refreshActiveCandidates($run, $taskFolder, $launcher, $grantedIds);
            $run['status'] = 'active';
            $run = $this->activate($run, $nodeId, $folder, $taskFolder, $launcher);

            return $this->advance($run);
        }
        $lease = $this->hold($run['id']);
        try {
            if ((int) $this->store->get($run['id'])['revision'] !== (int) $run['revision']) {
                throw new \AgentWork\Domain\MissionException('concurrent_update_retry');
            }
            $node = $run['payload']['nodes'][$nodeId] ?? [];
            $eligibleWhoIds = $this->steps->eligibleWhoIds($run, $node, $taskFolder, $launcher);
            $taskId = (string) ($step['task_id'] ?? ($step['task_ids'][0] ?? ''));
            if ($taskId !== '') {
                try {
                    $task = $this->tasks->ofId(new Id($taskId));
                    if (!in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                        $existing = $task->getAssignees();
                        $existingIds = array_map(static fn (UserEntity $person): string => (string) $person->getId(), $existing);
                        $added = array_values(array_filter(
                            $granted,
                            static fn (UserEntity $person): bool => in_array((string) $person->getId(), $eligibleWhoIds, true)
                                && !in_array((string) $person->getId(), $existingIds, true),
                        ));
                        if ($added !== []) {
                            $merged = [...$existing, ...$added];
                            $task->setAssignees($merged);
                            $this->tasks->flush();
                            $this->steps->notifyAssigned($task, $actor, $added);
                            $run['payload']['steps'][$nodeId]['assignee'] = (string) $merged[0]->getId();
                            $run['payload']['steps'][$nodeId]['assignees'] = array_map(
                                static fn (UserEntity $person): string => (string) $person->getId(),
                                $merged,
                            );
                            $run['payload']['steps'][$nodeId]['assignee_name'] = implode(', ', array_map(self::nameOf(...), $merged));
                        }
                    }
                } catch (Throwable) {
                    // Task gone; the remaining state still saves cleanly.
                }
            }
            $run = $this->refreshActiveCandidates($run, $taskFolder, $launcher, $grantedIds);

            return $this->store->save($run);
        } finally {
            $this->store->release($run['id'], $lease);
        }
    }

    /**
     * After folder access is granted, refreshes the candidate list on any active « Designate » or « Share out »
     * step (both on the run payload and in its open task metadata) and clears newly granted users from sibling alerts.
     *
     * @param list<string> $grantedIds
     */
    private function refreshActiveCandidates(
        array $run,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
        array $grantedIds,
    ): array {
        $flushed = false;
        foreach ((array) ($run['payload']['steps'] ?? []) as $stepId => $stepState) {
            if (($stepState['status'] ?? '') !== 'active') {
                continue;
            }
            $stepNode = $run['payload']['nodes'][$stepId] ?? null;
            if (!is_array($stepNode)) {
                continue;
            }
            if (!empty($stepState['missing_access'])) {
                $remaining = array_values(array_filter(
                    (array) $stepState['missing_access'],
                    static fn (array $one): bool => !in_array((string) ($one['id'] ?? ''), $grantedIds, true),
                ));
                if ($remaining === []) {
                    unset($run['payload']['steps'][$stepId]['missing_access']);
                    if (!empty($stepState['access_task_id'])) {
                        $this->closeTasks([(string) $stepState['access_task_id']], WorkFolderTaskStatus::DONE);
                        unset($run['payload']['steps'][$stepId]['access_task_id']);
                    }
                } else {
                    $run['payload']['steps'][$stepId]['missing_access'] = $remaining;
                }
            }
            if (!in_array($stepNode['type'] ?? '', [ProcessTemplates::DESIGNATE, 'share'], true)) {
                continue;
            }
            $fresh = $this->steps->candidatesFor($run, $stepNode, $taskFolder, $launcher);
            $run['payload']['steps'][$stepId]['candidates'] = $fresh;
            $taskIds = array_values(array_unique(array_filter(
                (array) ($stepState['task_ids'] ?? [$stepState['task_id'] ?? null]),
                static fn (mixed $id): bool => is_string($id) && $id !== '',
            )));
            foreach ($taskIds as $openTaskId) {
                try {
                    $task = $this->tasks->ofId(new Id($openTaskId));
                    if (in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                        continue;
                    }
                    $metadata = (array) $task->getMetadata();
                    $metadata['process_candidates'] = $fresh;
                    $task->setMetadata($metadata);
                    $flushed = true;
                } catch (Throwable) {
                    // Ignore missing task.
                }
            }
        }
        if ($flushed) {
            $this->tasks->flush();
        }

        return $run;
    }

    /**
     * Reassigns an active or blocked step to another member who can see the project folder.
     */
    public function reassign(array $run, string $nodeId, UserEntity $actor, string $personId): array
    {
        $step = $run['payload']['steps'][$nodeId] ?? [];
        if (!in_array($step['status'] ?? '', ['active', 'blocked'], true)) {
            throw new ValidationException(__('This step can no longer be reassigned.'), 'node');
        }
        [$folder, $taskFolder, $launcher] = $this->context($run);
        $person = $this->steps->resolveAssignee($personId, $taskFolder);
        if (in_array((string) $person->getId(), (array) ($step['forbidden'] ?? []), true)) {
            throw new ValidationException(__('This person is forbidden from this step.'), 'person');
        }
        if (!empty($step['access_task_id'])) {
            $this->closeTasks([(string) $step['access_task_id']], WorkFolderTaskStatus::DONE);
        }
        unset($run['payload']['steps'][$nodeId]['missing_access'], $run['payload']['steps'][$nodeId]['access_task_id']);
        $run['payload']['history'][] = [
            'node' => $nodeId, 'port' => 'reassigned', 'to' => self::nameOf($person),
            'by' => self::nameOf($actor), 'at' => ProcessClock::now(),
        ];
        $stepLabel = self::filledNodeLabel($run, $nodeId);
        if ($stepLabel !== '') {
            $toName = self::nameOf($person);
            $this->recordTimeline($run, $this->steps->localized($actor, static fn (): string => __(
                'Step “:step” reassigned to :name',
                [':step' => $stepLabel, ':name' => $toName],
            )), 'ti-user-share');
        }
        if ($step['status'] === 'blocked') {
            $run['payload']['nodes'][$nodeId]['config']['who'] = ['type' => 'user', 'id' => (string) $person->getId()];
            unset($run['payload']['nodes'][$nodeId]['config']['others']);
            $run['status'] = 'active';
            $run = $this->activate($run, $nodeId, $folder, $taskFolder, $launcher);

            return $this->advance($run);
        }
        $lease = $this->hold($run['id']);
        try {
            if ((int) $this->store->get($run['id'])['revision'] !== (int) $run['revision']) {
                throw new \AgentWork\Domain\MissionException('concurrent_update_retry');
            }
            $open = [];
            foreach ((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])) as $taskId) {
                try {
                    $task = $this->tasks->ofId(new Id((string) $taskId));
                } catch (Throwable) {
                    continue;
                }
                if (!in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                    $open[] = $task;
                }
            }
            if ($open !== []) {
                $kept = $open[0];
                $kept->setAssignees([$person]);
                foreach (array_slice($open, 1) as $extra) {
                    $extra->setStatus(WorkFolderTaskStatus::CANCELLED);
                }
                $this->tasks->flush();
                $this->steps->notifyAssigned($kept, $actor, [$person]);
                $run['payload']['steps'][$nodeId]['task_id'] = (string) $kept->getId();
                if (isset($step['task_ids'])) {
                    $run['payload']['steps'][$nodeId]['task_ids'] = [(string) $kept->getId()];
                }
            }
            $run['payload']['steps'][$nodeId]['assignee'] = (string) $person->getId();
            $run['payload']['steps'][$nodeId]['assignees'] = [(string) $person->getId()];
            $run['payload']['steps'][$nodeId]['assignee_name'] = self::nameOf($person);

            return $this->store->save($run);
        } finally {
            $this->store->release($run['id'], $lease);
        }
    }

    /**
     * A task added to this folder's run only (08/11), before a step not reached yet: the arrows that led
     * to it lead to the new task, which leads to it. The process drawn stays as it was.
     */
    public function addStep(array $run, string $beforeId, UserEntity $person, string $label, bool $mine, int $dueDays): array
    {
        if (
            $run['status'] !== 'active' || !isset($run['payload']['nodes'][$beforeId])
            || isset($run['payload']['steps'][$beforeId])
            || $run['payload']['nodes'][$beforeId]['type'] === 'start'
        ) {
            throw new ValidationException(__('A step can only be added before a step not reached yet.'), 'node');
        }
        $who = $mine ? ['type' => 'user', 'id' => (string) $person->getId()] : ['type' => 'launcher'];
        // The new block checked as any block drawn, alone between a start and an end.
        $checked = ProcessTemplates::checked([
            'name' => (string) $run['payload']['name'],
            'nodes' => [
                ['id' => 's', 'type' => 'start'],
                ['id' => 'added', 'type' => 'task', 'label' => $label, 'config' => ['who' => $who, 'due_days' => $dueDays]],
                ['id' => 'e', 'type' => 'end'],
            ],
            'edges' => [['from' => 's', 'to' => 'added'], ['from' => 'added', 'to' => 'e']],
        ]);
        $node = $checked['nodes'][1];
        if (trim((string) $node['label']) === '') {
            throw new ValidationException(__('Name the step to add.'), 'label');
        }
        $nodeId = 'added-' . bin2hex(random_bytes(4));
        $node['id'] = $nodeId;
        $node['added'] = ['by' => self::nameOf($person), 'at' => ProcessClock::now()];
        $run['payload']['nodes'][$nodeId] = $node;
        foreach ($run['payload']['edges'] as $index => $edge) {
            if ($edge['to'] === $beforeId) {
                $run['payload']['edges'][$index]['to'] = $nodeId;
            }
        }
        $run['payload']['edges'][] = ['from' => $nodeId, 'to' => $beforeId, 'port' => 'next'];

        return $this->store->save($run);
    }

    /** An « on demand » step asked for before it is reached (08/11), or no longer. */
    public function ask(array $run, string $nodeId, bool $asked): array
    {
        if (
            $run['status'] !== 'active' || empty($run['payload']['nodes'][$nodeId]['config']['on_demand'])
            || isset($run['payload']['steps'][$nodeId])
        ) {
            throw new ValidationException(__('This step is already reached.'), 'node');
        }
        $list = array_values(array_diff((array) ($run['payload']['asked'] ?? []), [$nodeId]));
        $run['payload']['asked'] = $asked ? [...$list, $nodeId] : $list;

        return $this->store->save($run);
    }

    private static function nameOf(UserEntity $person): string
    {
        return trim($person->getFirstName()->value . ' ' . $person->getLastName()->value);
    }

    /** The work of a step begins: its tasks given, its Agent asked, its folder changed. */
    private function work(
        array $run,
        string $nodeId,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        $node = $run['payload']['nodes'][$nodeId];
        $started = in_array($node['type'], ['agent', 'folder'], true)
            ? $this->steps->start($run, $node, $folder, $launcher)
            : $this->steps->start($run, $node, $taskFolder, $launcher);
        $run['payload']['steps'][$nodeId] += $started;
        // A « Folder » block that opened a folder (08/12): the run goes on in it, its tasks and Agents with it.
        if (isset($started['folder_id'])) {
            $run['payload']['folder_id'] = $started['folder_id'];
            $run['payload']['task_folder_id'] = $started['folder_id'];
        }
        if (!empty($started['missing_access']) && is_array($started['missing_access'])) {
            $run = $this->alertMissingAccess($run, $nodeId, $taskFolder, $launcher, $started['missing_access']);
        }

        return $run;
    }

    /** A task given by a run changed: syncs its assignees onto the step and moves the run on at once. */
    public function taskChanged(WorkFolderTaskEntity $task): void
    {
        $metadata = $task->getMetadata() ?? [];
        $runId = $metadata['process_run'] ?? null;
        if (!is_string($runId)) {
            return;
        }
        try {
            $run = $this->get($runId, (string) $task->getFolder()->getWorkspace()->getId());
            $nodeId = (string) ($metadata['process_node'] ?? '');
            $run = $this->syncTaskAssignees($run, $task, $nodeId);
            if (
                $nodeId !== ''
                && $task->getStatus() === WorkFolderTaskStatus::DONE
                && ($run['payload']['steps'][$nodeId]['status'] ?? '') === 'active'
            ) {
                $nodeType = (string) ($run['payload']['nodes'][$nodeId]['type'] ?? '');
                $announced = (array) ($run['payload']['thread_announced'] ?? []);
                $doneKey = 'userdone:' . $nodeId . ':' . (string) $task->getId();
                if (
                    in_array($nodeType, ['task', 'document', 'meeting'], true)
                    && !in_array($doneKey, $announced, true)
                ) {
                    $actor = $task->getAssignee() ?? $task->getCreator();
                    if ($actor instanceof UserEntity) {
                        $announced[] = $doneKey;
                        $run['payload']['thread_announced'] = array_slice($announced, -120);
                        $doneLabel = $this->steps->localized($actor, static fn (): string => $nodeType === 'meeting'
                            ? p__('button', 'Meeting held')
                            : __('Task completed'));
                        $this->recordUserAction($run, $nodeId, $actor, $doneLabel);
                    }
                }
            }
            $this->advance($run);
        } catch (Throwable $error) {
            error_log('process run ' . $runId . ': ' . $error->getMessage());
        }
    }

    /**
     * An Agent's work is over (30/12): the run whose step it was goes on now, not at the minute's pass, which stays
     * the fallback. Never an obstacle to the work itself.
     */
    public function missionEnded(array $mission): void
    {
        foreach ($this->store->listByStatuses(self::KIND, $mission['workspace_id'], ['active']) as $run) {
            if (!in_array($mission['id'], array_column((array) ($run['payload']['steps'] ?? []), 'mission_id'), true)) {
                continue;
            }
            try {
                $this->advance($run);
            } catch (Throwable $error) {
                error_log('process run ' . $run['id'] . ': ' . $error->getMessage());
            }
        }
    }

    /** Reflects task-card assignee edits directly on the active process step. */
    private function syncTaskAssignees(array $run, WorkFolderTaskEntity $task, string $nodeId): array
    {
        $step = $run['payload']['steps'][$nodeId] ?? null;
        if (
            $nodeId === '' || !is_array($step) || ($step['status'] ?? '') !== 'active'
            || in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)
        ) {
            return $run;
        }
        $taskId = (string) $task->getId();
        $stepTaskIds = array_map('strval', (array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])));
        if (!in_array($taskId, $stepTaskIds, true)) {
            return $run;
        }
        $people = [];
        foreach ($stepTaskIds as $id) {
            try {
                $one = $id === $taskId ? $task : $this->tasks->ofId(new Id($id));
            } catch (Throwable) {
                continue;
            }
            if (in_array($one->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                continue;
            }
            foreach ($one->getAssignees() as $person) {
                $people[(string) $person->getId()] = $person;
            }
        }
        if ($people === []) {
            return $run;
        }
        $ids = array_keys($people);
        $current = array_map('strval', (array) ($step['assignees'] ?? array_filter([$step['assignee'] ?? null])));
        if ($ids === $current) {
            return $run;
        }
        $lease = $this->hold($run['id']);
        try {
            $fresh = $this->store->get($run['id']);
            if ((int) $fresh['revision'] !== (int) $run['revision']) {
                return $fresh;
            }
            $fresh['payload']['steps'][$nodeId]['assignee'] = $ids[0];
            $fresh['payload']['steps'][$nodeId]['assignees'] = $ids;
            $fresh['payload']['steps'][$nodeId]['assignee_name'] = implode(', ', array_map(self::nameOf(...), array_values($people)));

            return $this->store->save($fresh);
        } finally {
            $this->store->release($run['id'], $lease);
        }
    }

    /**
     * Stops the run. Its steps under way stop with it and their tasks close (09/11): they no
     * longer wait in « My tasks » for a process that will not go on.
     */
    public function cancel(array $run): array
    {
        if (in_array($run['status'], ['active', 'blocked'], true)) {
            $run['status'] = 'cancelled';
            foreach ($run['payload']['steps'] ?? [] as $nodeId => $step) {
                if (!in_array($step['status'] ?? '', ['active', 'blocked'], true)) {
                    continue;
                }
                $run['payload']['steps'][$nodeId]['status'] = 'stopped';
                $run['payload']['steps'][$nodeId]['ended_at'] = ProcessClock::now();
                $toClose = (array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null]));
                if (!empty($step['access_task_id'])) {
                    $toClose[] = (string) $step['access_task_id'];
                }
                $this->closeTasks($toClose);
                $this->closeTasks((array) ($step['incident_task_ids'] ?? []));
                $this->closeTasks((array) ($step['wait_task_ids'] ?? array_filter([$step['wait_task_id'] ?? null])));
            }
            $run = $this->store->save($run);
            $runName = trim((string) ($run['payload']['name'] ?? ''));
            if ($runName !== '') {
                // Only the launcher's language is needed: a run stops too when its project is gone (11/12).
                $launcher = $this->users->ofId(new Id((string) $run['payload']['launcher_id']));
                $this->recordTimeline($run, $this->steps->localized($launcher, static fn (): string => __(
                    'Process “:name” stopped',
                    [':name' => $runName],
                )), 'ti-player-stop');
            }
        }

        return $run;
    }

    /**
     * How many Agents are at work in these runs right now: what a pause would really stop (18/12).
     *
     * @param list<array<string, mixed>> $runs
     */
    public function agentsAtWork(array $runs, WorkFolderEntity $folder): int
    {
        $count = 0;
        foreach ($runs as $run) {
            foreach ((array) $run['payload']['steps'] as $step) {
                $missionId = (string) ($step['mission_id'] ?? '');
                if (($step['status'] ?? '') === 'active' && $missionId !== '') {
                    $count += (int) $this->steps->agentAtWork($folder->getWorkspace(), $missionId);
                }
            }
        }

        return $count;
    }

    /**
     * The runs under way in a folder and in what is under it (18/12): those its trash pauses, and what the
     * confirmation window names before anyone deletes.
     *
     * @return list<array<string, mixed>>
     */
    public function liveUnder(WorkFolderEntity $folder): array
    {
        $ids = self::treeIds($folder);
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $live = [];
        $offset = 0;
        do {
            $batch = $this->store->listByStatuses(self::KIND, $workspaceId, ['active', 'blocked'], 500, $offset);
            foreach ($batch as $run) {
                $payload = $run['payload'];
                $homes = [(string) ($payload['folder_id'] ?? ''), (string) ($payload['task_folder_id'] ?? '')];
                if (isset($ids[$homes[0]]) || isset($ids[$homes[1]])) {
                    $live[] = $run;
                }
            }
            $size = count($batch);
            $offset += $size;
        } while ($size === 500);

        return $live;
    }

    /** @return array<string, true> */
    private static function treeIds(WorkFolderEntity $folder): array
    {
        $ids = [(string) $folder->getId() => true];
        foreach ($folder->getChildren() as $child) {
            $ids += self::treeIds($child);
        }

        return $ids;
    }

    /**
     * A project in the trash pauses its runs (essai 17/12: the run went on, its tasks and its Agents with it, for a
     * project no one could see). Paused, not stopped: the trash gives 30 days to restore, and a stopped run cannot
     * come back. Nothing moves until someone resumes it; an Agent at work is stopped, best effort.
     *
     * @return list<string> the runs paused, for whoever undoes the deletion at once
     */
    public function pauseUnder(WorkFolderEntity $folder, UserEntity $actor): array
    {
        $paused = [];
        foreach ($this->liveUnder($folder) as $run) {
            try {
                $run['payload']['paused'] = ['at' => ProcessClock::now(), 'by' => (string) $actor->getId()];
                $run['status'] = 'paused';
                $run = $this->store->save($run);
                $paused[] = (string) $run['id'];
            } catch (Throwable $error) {
                error_log('process run ' . $run['id'] . ' pause: ' . $error->getMessage());
                continue;
            }
            // An Agent stopped at work starts its step again when the run resumes: the pause is not its failure.
            $stopped = false;
            foreach ((array) $run['payload']['steps'] as $nodeId => $step) {
                if (
                    ($step['status'] ?? '') === 'active' && !empty($step['mission_id'])
                    && $this->steps->stopMission($folder->getWorkspace(), (string) $step['mission_id'], $actor)
                ) {
                    $run['payload']['steps'][$nodeId]['stopped_by_pause'] = true;
                    $stopped = true;
                }
            }
            if ($stopped) {
                try {
                    $run = $this->store->save($run);
                } catch (Throwable $error) {
                    error_log('process run ' . $run['id'] . ' pause: ' . $error->getMessage());
                }
            }
            $this->recordTimeline($run, $this->steps->localized($actor, static fn (): string => __(
                'Process “:name” paused: its project is in the trash',
                [':name' => trim((string) ($run['payload']['name'] ?? ''))],
            )), 'ti-player-pause');
        }

        return $paused;
    }

    /** Resumes a run its project's trash paused: it takes up where it stood, by hand only. */
    public function resume(array $run, UserEntity $person): array
    {
        if ($run['status'] !== 'paused') {
            return $run;
        }
        unset($run['payload']['paused']);
        $run['status'] = self::status($run);
        $run['next_at'] = ProcessClock::now();
        // The Agents the pause stopped take their step up again, with a new work (18/12).
        [$folder, $taskFolder, $launcher] = $this->context($run);
        foreach ((array) $run['payload']['steps'] as $nodeId => $step) {
            if (!empty($step['stopped_by_pause']) && ($step['status'] ?? '') === 'active') {
                $run = $this->activate($run, (string) $nodeId, $folder, $taskFolder, $launcher);
            }
        }
        $run['status'] = self::status($run);
        $run = $this->store->save($run);
        $this->recordTimeline($run, $this->steps->localized($person, static fn (): string => __(
            'Process “:name” resumed',
            [':name' => trim((string) ($run['payload']['name'] ?? ''))],
        )), 'ti-player-play');

        return $this->advance($run);
    }

    public function get(string $runId, string $workspaceId): array
    {
        try {
            $run = $this->store->get($runId, $workspaceId);
        } catch (Throwable $error) {
            throw new ValidationException(__('Unknown run.'), 'id', previous: $error);
        }
        if ($run['kind'] !== self::KIND) {
            throw new ValidationException(__('Unknown run.'), 'id');
        }

        return $run;
    }

    /**
     * @param ?UserEntity $viewer whoever reads them: the mail an approval waiting for them shows rides on its step
     *                            (lot 11.2 of « Projets »), so the Chat's « À vous » sends it as the task card does
     * @return list<array<string, mixed>> the folder's runs, newest first
     */
    public function ofFolder(WorkFolderEntity $folder, ?UserEntity $viewer = null): array
    {
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $runs = $this->store->list(self::KIND, $workspaceId, (string) $folder->getId(), 20);
        // Recette 09/11: a process launched on a client works in a project of its own; the project shows it too,
        // so whoever works there sees where it stands. Its steps are answered by the run, wherever it is shown.
        $seen = [];
        foreach ($runs as $run) {
            $seen[(string) $run['id']] = true;
        }
        if ($folder->getType() === WorkFolderType::PROJECT) {
            foreach ($folder->getAncestors() as $ancestor) {
                foreach ($this->store->list(self::KIND, $workspaceId, (string) $ancestor->getId(), 50) as $run) {
                    if (
                        !isset($seen[(string) $run['id']])
                        && (
                            ($run['payload']['task_folder_id'] ?? '') === (string) $folder->getId()
                            || ($run['payload']['folder_id'] ?? '') === (string) $folder->getId()
                        )
                    ) {
                        $seen[(string) $run['id']] = true;
                        $runs[] = $run;
                    }
                }
            }
        }
        usort($runs, static fn (array $left, array $right): int => $right['created_at'] <=> $left['created_at']);

        return array_map(fn (array $run): array => $this->viewFor($run, $viewer), $runs);
    }

    /** A run's view, with approval mails and completed Agent reports attached to their steps. */
    private function viewFor(array $run, ?UserEntity $viewer): array
    {
        $view = $this->view($run);
        $steps = (array) $view['steps'];
        $workspaceId = (string) ($run['workspace_id'] ?? '');
        $priorReport = null;
        $priorReportChecked = false;

        foreach ((array) ($run['payload']['steps'] ?? []) as $nodeId => $step) {
            if (!is_array($step)) {
                continue;
            }
            $node = (array) ($run['payload']['nodes'][$nodeId] ?? []);
            $type = (string) ($node['type'] ?? '');
            $status = (string) ($step['status'] ?? '');

            // Attach completed Agent step's report so the Phases pane links straight to it.
            if ($type === 'agent' && $status === 'done' && !empty($step['mission_id'])) {
                $report = $this->steps->missionReport($workspaceId, (string) $step['mission_id'], $viewer);
                if ($report !== null) {
                    $steps[$nodeId] = (array) $steps[$nodeId] + ['report' => $report];
                }
            }

            if ($run['status'] !== 'active' || $status !== 'active') {
                continue;
            }

            // Attach the preceding Agent's report onto the active human decision/task step so
            // nobody has to decide ("Complet / Incomplet / Très flou") blind.
            if (in_array($type, ['choice', 'approval', 'task', 'designate', 'ask', 'share', 'present'], true)) {
                if (!$priorReportChecked) {
                    $priorReport = $this->steps->reportDetailsBefore($run, $viewer);
                    $priorReportChecked = true;
                }
                if ($priorReport !== null) {
                    $steps[$nodeId] = (array) $steps[$nodeId] + ['prior_report' => $priorReport];
                }
            }

            if ($viewer === null || $type !== 'approval') {
                continue;
            }
            try {
                $mail = $this->approvalMail($run, (string) $nodeId, $viewer);
            } catch (Throwable) {
                // Not the viewer's to answer: no mail to show them.
                $mail = null;
            }
            if ($mail !== null) {
                $steps[$nodeId] = (array) $steps[$nodeId] + ['mail' => $mail];
            }
        }
        $view['steps'] = (object) $steps;

        return $view;
    }

    /**
     * What going back to the step of a missing value does again (28/12): told before anyone says yes to it.
     *
     * @return list<string>
     */
    private static function doneSince(array $payload, string $from): array
    {
        $since = [];
        foreach ($payload['history'] as $entry) {
            $since = $entry['node'] === $from ? [$from] : [...$since, $entry['node']];
        }
        $silent = ['if', 'start', 'end', ProcessTemplates::TOGETHER, ProcessTemplates::RACE];
        $labels = [];
        foreach (array_unique($since) as $nodeId) {
            $node = $payload['nodes'][$nodeId] ?? null;
            if ($node !== null && !in_array($node['type'], $silent, true)) {
                $labels[] = ProcessSteps::filled($node, (array) ($payload['answers'] ?? []))['label'];
            }
        }

        return $labels;
    }

    /** @SuppressWarnings(PHPMD.StaticAccess) */
    public function view(array $run): array
    {
        $payload = $run['payload'];
        $steps = self::withReminders($run);
        // An Agent that has finished, or only waits, is not « working » (18/12).
        foreach ($steps as $nodeId => $step) {
            if (($step['status'] ?? '') === 'active' && !empty($step['mission_id'])) {
                $steps[$nodeId]['agent_state'] = $this->steps
                    ->agentState((string) $run['workspace_id'], (string) $step['mission_id']);
            }
        }

        return [
            'id' => $run['id'], 'status' => $run['status'], 'name' => $payload['name'],
            'process_id' => $payload['process_id'], 'folder_id' => $payload['folder_id'],
            'task_folder_id' => $payload['task_folder_id'], 'launcher_id' => $payload['launcher_id'],
            'nodes' => array_values(array_map(
                // « expects »: the way an « If » still ahead will take,
                // so the ways left out are not shown as to come.
                static fn (array $node): array => ProcessSteps::filled($node, (array) ($payload['answers'] ?? []))
                    + array_filter(['expects' => ProcessSteps::foreseen(
                        $node,
                        ProcessValues::visible((array) ($payload['answers'] ?? []), $node),
                    )]),
                $payload['nodes'],
            )),
            'edges' => $payload['edges'], 'answers' => ProcessValues::latest((array) ($payload['answers'] ?? [])),
            'asked' => $payload['asked'] ?? [],
            'steps' => (object) $steps, 'history' => array_slice($payload['history'], -50),
            'started_at' => $payload['started_at'], 'updated_at' => (int) $run['updated_at'],
            'conversation_id' => $payload['conversation_id'] ?? null,
            'paused_at' => $payload['paused']['at'] ?? null,
        ];
    }

    /**
     * A run is followed in the Chat (lot 11.4 of « Projets »): launched there, it is already in its conversation; launched
     * without one (a Routine, an event of the project), it opens its own in its project; one that follows another posts
     * its card in that one's conversation. A conversation that cannot be made never stops the run.
     */
    private function threadOf(array $run, string $conversationId, string $name, WorkFolderEntity $project, UserEntity $person, int $chain): array
    {
        if ($this->threads === null || ($conversationId !== '' && $chain === 0)) {
            return $run;
        }
        try {
            if ($conversationId !== '') {
                $this->threads->post($conversationId, $run['id'], $name, $project);
            } else {
                $conversationId = $this->threads->open($run['id'], $name, $project, $person);
            }
            $run['payload']['conversation_id'] = $conversationId;
        } catch (Throwable $error) {
            error_log('process run ' . $run['id'] . ' conversation: ' . $error->getMessage());
        }

        return $run;
    }

    /** The tasks of a run go in a project: the folder itself, or, on a team, a project made for the run in it. */
    private function taskFolder(WorkFolderEntity $folder, string $name, UserEntity $launcher): WorkFolderEntity
    {
        if ($folder->getType() === WorkFolderType::PROJECT) {
            return $folder;
        }
        try {
            $workspace = $folder->getWorkspace();
            $project = $this->folderService->create(
                $workspace,
                WorkFolderType::PROJECT,
                $name,
                $launcher,
                parent: $folder,
            );
        } catch (Throwable $error) {
            $message = __('A process starts on a project or a team.');
            throw new ValidationException($message, 'folder_id', previous: $error);
        }
        // The team's routines hear the project a process opens, as one created by hand (27/10).
        $this->missionEvents?->folderCreated($project);

        return $project;
    }

    /**
     * Seen on the recette (13/12): the account that held a step was deleted; its task stayed with nobody and the
     * run went on naming that person, for ever. A step whose open tasks are held by erased accounts only goes
     * back to the launcher, who finds it in « My tasks ».
     */
    private function stepsLeftAlone(array $run, UserEntity $launcher): array
    {
        foreach ($run['payload']['steps'] as $nodeId => $step) {
            if ($step['status'] !== 'active' || empty($step['assignee'])) {
                continue;
            }
            $open = [];
            foreach ((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])) as $taskId) {
                try {
                    $task = $this->tasks->ofId(new Id((string) $taskId));
                } catch (Throwable) {
                    continue;
                }
                if (in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                    continue;
                }
                foreach ($task->getAssignees() as $person) {
                    if ($person->getErasedAt() === null) {
                        continue 3;
                    }
                }
                $open[] = $task;
            }
            if ($open === []) {
                continue;
            }
            foreach ($open as $task) {
                $task->setAssignees([$launcher]);
            }
            $this->tasks->flush();
            $run['payload']['steps'][$nodeId]['assignee'] = (string) $launcher->getId();
            $run['payload']['steps'][$nodeId]['assignees'] = [(string) $launcher->getId()];
            $run['payload']['steps'][$nodeId]['assignee_name'] = self::nameOf($launcher);
            $run['payload']['history'][] = [
                'node' => $nodeId, 'port' => 'reassigned', 'to' => self::nameOf($launcher), 'at' => ProcessClock::now(),
            ];
        }

        return $run;
    }

    /** Reminders and lateness of the steps still waiting (06/11): their trouble never stops the run. */
    private function followUps(array $run, WorkFolderEntity $taskFolder, UserEntity $launcher): array
    {
        $run = $this->latePhases($run, $taskFolder, $launcher);
        foreach ($run['payload']['steps'] as $nodeId => $step) {
            if ($step['status'] !== 'active') {
                continue;
            }
            try {
                $node = $run['payload']['nodes'][$nodeId];
                $run['payload']['steps'][$nodeId] = $this->steps->followUp($run, $node, $step, $taskFolder, $launcher)
                    + $step;
            } catch (Throwable $error) {
                error_log('process follow-up ' . $run['id'] . ': ' . $error->getMessage());
            }
        }

        return $run;
    }

    /**
     * A phase with a deadline (08/11): from its first step reached, once its days are over and a step of it
     * still waits, « late_who » is told, once.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    private function latePhases(array $run, WorkFolderEntity $taskFolder, UserEntity $launcher): array
    {
        foreach ((array) ($run['payload']['phases'] ?? []) as $phase) {
            $name = mb_strtolower($phase['name']);
            if (empty($phase['late_who']) || isset($run['payload']['phases_told'][$name])) {
                continue;
            }
            $began = null;
            $waiting = false;
            foreach ($run['payload']['steps'] as $nodeId => $step) {
                if (mb_strtolower(trim((string) ($run['payload']['nodes'][$nodeId]['config']['phase'] ?? ''))) === $name) {
                    $began = min($began ?? PHP_INT_MAX, (int) ($step['started_at'] ?? ProcessClock::now()));
                    $waiting = $waiting || $step['status'] === 'active';
                }
            }
            $falls = $began === null ? 0 : ProcessSteps::dueAt($began, (int) $phase['due_days'], ProcessSteps::countsWorkingDays($run));
            if ($began !== null && $waiting && ProcessClock::now() >= $falls) {
                $this->steps->phaseLate($run, $phase, $taskFolder, $launcher);
                $run['payload']['phases_told'][$name] = ProcessClock::now();
            }
        }

        return $run;
    }

    /** The task of a step that waits for this person's answer. */
    private function waitingTask(array $run, string $nodeId, string $type, UserEntity $user): WorkFolderTaskEntity
    {
        $step = $run['payload']['steps'][$nodeId] ?? null;
        $node = $run['payload']['nodes'][$nodeId] ?? null;
        $waiting = $run['status'] === 'active'
            // An action asks its approval like an approval block (08/12).
            && (($node['type'] ?? '') === $type || ($type === 'approval' && ($node['type'] ?? '') === 'action'))
            && ($step['status'] ?? '') === 'active';
        if (!$waiting) {
            throw new ValidationException(__('This step no longer waits for an answer.'), 'node');
        }
        $userId = (string) $user->getId();
        // One task, or one for each person of an approval given to several (06/11).
        $open = array_values(array_filter(
            array_map(
                fn (mixed $taskId): WorkFolderTaskEntity => $this->tasks->ofId(new Id((string) $taskId)),
                (array) ($step['task_ids'] ?? [$step['task_id']]),
            ),
            static fn (WorkFolderTaskEntity $task): bool => !in_array(
                $task->getStatus(),
                [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED],
                true,
            ),
        ));
        foreach ($open as $task) {
            if ($task->isAssignee($user)) {
                return $task;
            }
        }
        // Whoever launched answers in another's place, unless the block forbids them (06/11).
        $forbidden = in_array($userId, (array) ($step['forbidden'] ?? []), true);
        if ($open === [] || $run['payload']['launcher_id'] !== $userId || $forbidden) {
            throw new ValidationException(__('Only the person this step was given to answers it.'), 'node');
        }

        return $open[0];
    }

    /** @return array{0: WorkFolderEntity, 1: WorkFolderEntity, 2: UserEntity} */
    private function context(array $run): array
    {
        $payload = $run['payload'];

        return [
            $this->folders->ofId(new Id($payload['folder_id'])),
            $this->folders->ofId(new Id($payload['task_folder_id'])),
            $this->users->ofId(new Id($payload['launcher_id'])),
        ];
    }

    /** @return array<string, string> the active steps whose block is over, with the arrow to follow */
    private function endedSteps(array $run, WorkFolderEntity $folder, WorkFolderEntity $taskFolder): array
    {
        $ended = [];
        foreach ($run['payload']['steps'] as $nodeId => $step) {
            if ($step['status'] !== 'active') {
                continue;
            }
            $node = $run['payload']['nodes'][$nodeId];
            $port = match (true) {
                $node['type'] === ProcessTemplates::EACH && self::enoughOver($run, $nodeId) => self::ENOUGH,
                in_array($node['type'], [ProcessTemplates::TOGETHER, ProcessTemplates::EACH], true)
                    => self::allOver($run, $nodeId),
                default => $this->steps->outcome($node, $step, [$folder, $taskFolder], ProcessSteps::countsWorkingDays($run)),
            };
            if ($port !== null) {
                $ended[$nodeId] = $port;
            }
        }

        return $ended;
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    private function leave(
        array $run,
        string $nodeId,
        string $port,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        // A rival of a « first to come » block may have been closed earlier in this round.
        if (($run['payload']['steps'][$nodeId]['status'] ?? '') !== 'active') {
            return $run;
        }
        if (str_starts_with($port, '!')) {
            return $this->failed($run, $nodeId, substr($port, 1), $folder, $taskFolder, $launcher);
        }
        if (str_starts_with($port, ProcessSteps::HELD_PORT)) {
            $run['payload']['steps'][$nodeId]['meeting_id'] = substr($port, strlen(ProcessSteps::HELD_PORT));
            $port = 'next';
        }
        if ($port === ProcessSteps::OPEN) {
            $waitTaskIds = (array) ($run['payload']['steps'][$nodeId]['wait_task_ids'] ?? array_filter([$run['payload']['steps'][$nodeId]['wait_task_id'] ?? null]));
            if ($waitTaskIds !== []) {
                $this->closeTasks($waitTaskIds, WorkFolderTaskStatus::DONE);
            }
            $run['payload']['steps'][$nodeId]['opened'] = ProcessClock::now();
            $run['payload']['steps'][$nodeId]['started_at'] = ProcessClock::now();
            try {
                return $this->work($run, $nodeId, $folder, $taskFolder, $launcher);
            } catch (RuntimeException $error) {
                return $this->stopped($run, $nodeId, $error, $folder, $taskFolder, $launcher);
            }
        }
        if (str_starts_with($port, ProcessSteps::SILENT)) {
            $run['payload']['steps'][$nodeId]['silent'] = true;
            $port = substr($port, strlen(ProcessSteps::SILENT));
        }
        if ($port === ProcessSteps::PASS_ON) {
            $node = $run['payload']['nodes'][$nodeId];
            try {
                $passed = $this->steps->passOn($run, $node, $run['payload']['steps'][$nodeId], $taskFolder, $launcher);
            } catch (RuntimeException $error) {
                return $this->stopped($run, $nodeId, $error, $folder, $taskFolder, $launcher);
            }
            $run['payload']['steps'][$nodeId] = $passed + $run['payload']['steps'][$nodeId];

            return $run;
        }
        if ($port === self::ENOUGH) {
            $run = $this->closeItems($run, $nodeId);
            $run['payload']['steps'][$nodeId]['enough_reached'] = true;
            $port = 'after';
        }
        // « For each », one after the other (08/11): the next item starts once the last one is over.
        $step = $run['payload']['steps'][$nodeId];
        if (
            $port === 'after' && isset($step['items']) && $step['started'] < count($step['items'])
            && empty($step['enough_reached'])
        ) {
            return $this->repeat($run, $nodeId, $folder, $taskFolder, $launcher);
        }
        // What an Agent handed on (verrou 2, 07/12): the blocks after it read it like an answer.
        $given = $port === 'next'
            ? $this->steps->handedOn($run['payload']['nodes'][$nodeId], $run['payload']['steps'][$nodeId], $folder)
            : [];
        $node = $run['payload']['nodes'][$nodeId];
        $action = $port === 'next' && $node['type'] === 'action' ? $node : [];
        if ($given !== [] || $action !== []) {
            $run['payload']['answers'] = ProcessValues::merged(
                (array) ($run['payload']['answers'] ?? []),
                $given,
                $nodeId,
                ProcessValues::scope($node),
                $action,
            );
        }
        $run['payload']['steps'][$nodeId]['status'] = 'done';
        $run['payload']['steps'][$nodeId]['port'] = $port;
        $run['payload']['steps'][$nodeId]['ended_at'] = ProcessClock::now();
        if (!empty($run['payload']['steps'][$nodeId]['access_task_id'])) {
            $this->closeTasks([(string) $run['payload']['steps'][$nodeId]['access_task_id']], WorkFolderTaskStatus::DONE);
        }
        $run['payload']['history'][] = ['node' => $nodeId, 'port' => $port, 'at' => ProcessClock::now()];
        $run = $this->closeRivals($run, $nodeId);
        foreach ($run['payload']['edges'] as $edge) {
            if ($edge['from'] === $nodeId && $edge['port'] === $port) {
                $run = $this->activate($run, $edge['to'], $folder, $taskFolder, $launcher);
            }
        }

        return $run;
    }

    private function activate(
        array $run,
        string $nodeId,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        $count = (int) ($run['payload']['steps'][$nodeId]['count'] ?? 0) + 1;
        $run['payload']['steps'][$nodeId] = [
            'status' => 'active',
            'started_at' => ProcessClock::now(),
            'count' => $count,
        ];
        $run['payload']['answers'] = ProcessValues::outdated((array) ($run['payload']['answers'] ?? []), $nodeId);
        if ($count > self::MAX_REPEATS) {
            return $this->block($run, $nodeId, 'loop_limit', $taskFolder, $launcher);
        }
        $node = $run['payload']['nodes'][$nodeId];
        // « On demand » (08/11): left out unless someone asked for it in the folder.
        if (!empty($node['config']['on_demand']) && !in_array($nodeId, (array) ($run['payload']['asked'] ?? []), true)) {
            $run['payload']['steps'][$nodeId]['not_asked'] = true;

            return $run;
        }
        // « Opens when » (08/11): its work starts once the folder's event comes; a wait task keeps it visible in My tasks.
        if (!empty($node['config']['when'])) {
            try {
                $waiting = $this->steps->waitTask(
                    $run,
                    ['type' => 'wait'] + $node,
                    $taskFolder,
                    $launcher,
                    ['process_wait_event' => (string) $node['config']['when']],
                );
                if (isset($waiting['task_id'])) {
                    $run['payload']['steps'][$nodeId]['wait_task_id'] = $waiting['task_id'];
                    $run['payload']['steps'][$nodeId]['wait_task_ids'] = $waiting['task_ids'] ?? [$waiting['task_id']];
                }
            } catch (Throwable) {
                // Waiting stays active even if the task could not be created (e.g. unit mock).
            }

            return $run;
        }
        try {
            $run = $this->work($run, $nodeId, $folder, $taskFolder, $launcher);
        } catch (RuntimeException $error) {
            return $this->stopped($run, $nodeId, $error, $folder, $taskFolder, $launcher);
        }

        return match ($node['type']) {
            ProcessTemplates::TOGETHER => $this->fork($run, $nodeId, $folder, $taskFolder, $launcher),
            ProcessTemplates::EACH => $this->repeat($this->items($run, $nodeId), $nodeId, $folder, $taskFolder, $launcher),
            default => $run,
        };
    }

    /**
     * « For each » reached (08/11): the items of its list, as answered at launch. The blocks it repeats are
     * kept aside on the block the first time, and no longer reached from it: only their copies run.
     */
    private function items(array $run, string $nodeId): array
    {
        $node = $run['payload']['nodes'][$nodeId];
        if (!isset($node['body'])) {
            $edges = $run['payload']['edges'];
            $node['body'] = ProcessTemplates::body($nodeId, $edges);
            $node['entries'] = array_values(array_column(array_filter(
                $edges,
                static fn (array $edge): bool => $edge['from'] === $nodeId && $edge['port'] === 'next',
            ), 'to'));
            $run['payload']['nodes'][$nodeId] = $node;
            $run['payload']['edges'] = array_values(array_filter(
                $edges,
                static fn (array $edge): bool => $edge['from'] !== $nodeId || $edge['port'] !== 'next',
            ));
        }
        $list = '';
        foreach ((array) ($run['payload']['answers'] ?? []) as $answer) {
            if (ProcessTags::plain((string) $answer['label']) === ProcessTags::plain((string) $node['config']['list'])) {
                $list = (string) ($answer['whole'] ?? $answer['value']);
            }
        }
        $items = array_values(array_unique(array_filter(array_map(
            'trim',
            preg_split('/\R|[,;]/u', $list) ?: [],
        ), static fn (string $item): bool => $item !== '')));
        $run['payload']['steps'][$nodeId] += [
            'items' => array_slice($items, 0, self::MAX_ITEMS), 'started' => 0, 'branches' => [],
        ];

        return $run;
    }

    /**
     * The next items of a « For each »: all of them at once, or the next one alone. Each gets a copy of
     * the blocks, its {list} written as the item, joined to the block by an arrow « each » never followed.
     */
    private function repeat(
        array $run,
        string $nodeId,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        $node = $run['payload']['nodes'][$nodeId];
        $step = $run['payload']['steps'][$nodeId];
        $last = $node['config']['mode'] === 'one_by_one' ? $step['started'] + 1 : count($step['items']);
        $last = min($last, count($step['items']));
        $entries = [];
        for ($index = $step['started']; $index < $last; ++$index) {
            $suffix = '~' . $step['count'] . '.' . ($index + 1);
            $answers = [['label' => $node['config']['list'], 'type' => 'text', 'value' => $step['items'][$index]]];
            foreach ($node['body'] as $blockId) {
                $drawn = $run['payload']['nodes'][$blockId];
                $copy = ProcessSteps::filled($drawn, $answers);
                // The fields of an action stay as drawn: the item is one of the values it reads (28/12).
                if (isset($drawn['config']['arguments'])) {
                    $copy['config']['arguments'] = $drawn['config']['arguments'];
                }
                $run['payload']['nodes'][$blockId . $suffix] = [
                    'id' => $blockId . $suffix, 'item' => $step['items'][$index], 'each' => $nodeId,
                ] + $copy;
            }
            foreach ($run['payload']['edges'] as $edge) {
                if (in_array($edge['from'], $node['body'], true)) {
                    $run['payload']['edges'][] = ['from' => $edge['from'] . $suffix, 'to' => $edge['to'] . $suffix]
                        + $edge;
                }
            }
            foreach ($node['entries'] as $entry) {
                $run['payload']['edges'][] = ['from' => $nodeId, 'to' => $entry . $suffix, 'port' => 'each'];
                $entries[] = $entry . $suffix;
            }
        }
        $run['payload']['steps'][$nodeId]['started'] = $last;
        $run['payload']['steps'][$nodeId]['branches'] = $entries;
        foreach ($entries as $entry) {
            $run = $this->activate($run, $entry, $folder, $taskFolder, $launcher);
        }

        return $run;
    }

    /** « At the same time » (07/11): its branches start, and it waits on them, still active. */
    private function fork(
        array $run,
        string $nodeId,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        $branches = [];
        foreach ($run['payload']['edges'] as $edge) {
            if ($edge['from'] === $nodeId && $edge['port'] === 'next') {
                $branches[] = $edge['to'];
            }
        }
        $run['payload']['steps'][$nodeId]['branches'] = $branches;
        foreach ($branches as $branch) {
            $run = $this->activate($run, $branch, $folder, $taskFolder, $launcher);
        }

        return $run;
    }

    /** « after » once no block of the branches, nor any that follows them, is still at work. */
    private static function allOver(array $run, string $nodeId): ?string
    {
        $steps = $run['payload']['steps'];
        $queue = (array) ($steps[$nodeId]['branches'] ?? []);
        $seen = [$nodeId => true];
        while ($queue !== []) {
            $blockId = array_pop($queue);
            if (isset($seen[$blockId])) {
                continue;
            }
            $seen[$blockId] = true;
            // A blocked branch keeps the whole run stopped: never go on past it.
            if (in_array($steps[$blockId]['status'] ?? 'done', ['active', 'blocked'], true)) {
                return null;
            }
            foreach ($run['payload']['edges'] as $edge) {
                if ($edge['from'] === $blockId) {
                    $queue[] = $edge['to'];
                }
            }
        }

        return 'after';
    }

    /** The items of a « For each » over (08/11): something done for them, nothing still open. */
    private static function enoughOver(array $run, string $nodeId): bool
    {
        $enough = (int) ($run['payload']['nodes'][$nodeId]['config']['enough'] ?? 0);
        if ($enough < 1) {
            return false;
        }
        $suffix = '~' . (int) ($run['payload']['steps'][$nodeId]['count'] ?? 1) . '.';
        $items = [];
        foreach ($run['payload']['nodes'] as $blockId => $block) {
            $step = $run['payload']['steps'][$blockId] ?? null;
            $from = strrpos((string) $blockId, $suffix);
            if (($block['each'] ?? '') !== $nodeId || $step === null || $from === false) {
                continue;
            }
            $item = substr((string) $blockId, $from);
            $items[$item] = ($items[$item] ?? true) && !in_array($step['status'], ['active', 'blocked'], true);
        }

        return count(array_filter($items)) >= $enough;
    }

    /** The items of a « For each » still open once enough are over: their steps skipped, tasks closed. */
    private function closeItems(array $run, string $nodeId): array
    {
        foreach ($run['payload']['nodes'] as $blockId => $block) {
            $step = $run['payload']['steps'][$blockId] ?? [];
            if (($block['each'] ?? '') !== $nodeId || ($step['status'] ?? '') !== 'active') {
                continue;
            }
            $run['payload']['steps'][$blockId]['status'] = 'skipped';
            $run['payload']['steps'][$blockId]['ended_at'] = ProcessClock::now();
            $run['payload']['history'][] = ['node' => $blockId, 'port' => 'skipped', 'at' => ProcessClock::now()];
            $this->closeTasks((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])));
        }

        return $run;
    }

    /**
     * The first block of a « first to come » to end (06/11): the other blocks it started stop waiting,
     * and their open tasks close.
     */
    private function closeRivals(array $run, string $nodeId): array
    {
        $payload = $run['payload'];
        foreach ($payload['edges'] as $edge) {
            if ($edge['to'] !== $nodeId || $payload['nodes'][$edge['from']]['type'] !== ProcessTemplates::RACE) {
                continue;
            }
            foreach ($payload['edges'] as $rival) {
                $step = $payload['steps'][$rival['to']] ?? [];
                $other = $rival['from'] === $edge['from'] && $rival['to'] !== $nodeId;
                if (!$other || ($step['status'] ?? '') !== 'active') {
                    continue;
                }
                // ponytail: an Agent already at work keeps working; only tasks are closed.
                $run['payload']['steps'][$rival['to']]['status'] = 'skipped';
                $run['payload']['steps'][$rival['to']]['ended_at'] = ProcessClock::now();
                $run['payload']['history'][] = [
                    'node' => $rival['to'],
                    'port' => 'skipped',
                    'at' => ProcessClock::now(),
                ];
                $this->closeTasks((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])));
                $this->closeTasks((array) ($step['wait_task_ids'] ?? array_filter([$step['wait_task_id'] ?? null])));
            }
        }

        return $run;
    }

    private function closeTasks(array $taskIds, WorkFolderTaskStatus $status = WorkFolderTaskStatus::CANCELLED): void
    {
        foreach ($taskIds as $taskId) {
            try {
                $task = $this->tasks->ofId(new Id((string) $taskId));
            } catch (Throwable) {
                continue;
            }
            if (!in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                $task->setStatus($status);
            }
        }
        $this->tasks->flush();
    }

    /** Why a step stopped, kept on it in words (28/12): the field and the step to look at, never the value. */
    private function stopped(
        array $run,
        string $nodeId,
        RuntimeException $error,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        $reason = $error->getMessage();
        // A sentence, and not one of the codes the screen puts into words.
        if (preg_match('/\s/', $reason) === 1) {
            $run['payload']['steps'][$nodeId]['reason_detail'] = $reason;
        }
        if ($error instanceof ProcessAccessException) {
            $run['payload']['steps'][$nodeId]['missing_access'] = $error->people();
        }
        if ($error instanceof ProcessActionException) {
            $reason = 'action_' . $error->kind;
            $run['payload']['steps'][$nodeId]['stop'] = ['kind' => $error->kind] + $error->about;
            // Neither done nor failed: « si échec » could send it twice, so a person looks first.
            if ($error->kind === ProcessActionException::UNCERTAIN) {
                return $this->block($run, $nodeId, $reason, $taskFolder, $launcher);
            }
        }

        return $this->failed($run, $nodeId, $reason, $folder, $taskFolder, $launcher);
    }

    /**
     * A step that could not go on (verrou 6, 08/12): it takes its « si échec » way when the process draws one,
     * the reason kept on the step; otherwise the run stops there.
     */
    private function failed(
        array $run,
        string $nodeId,
        string $reason,
        WorkFolderEntity $folder,
        WorkFolderEntity $taskFolder,
        UserEntity $launcher,
    ): array {
        $node = $run['payload']['nodes'][$nodeId] ?? [];
        $step = $run['payload']['steps'][$nodeId] ?? [];
        $info = $this->steps->failureInfo($node, $step, $folder);
        $detail = is_string($info['detail'] ?? null) && $info['detail'] !== '' ? $info['detail'] : null;
        $repeated = !empty($info['repeated']);
        if ($detail !== null) {
            $run['payload']['steps'][$nodeId]['reason_detail'] = $detail;
        }
        foreach ($run['payload']['edges'] as $edge) {
            if ($edge['from'] === $nodeId && $edge['port'] === ProcessTemplates::FAILED) {
                $run['payload']['steps'][$nodeId]['reason'] = $reason;
                if ($repeated) {
                    try {
                        $run['payload']['steps'][$nodeId]['incident_task_ids'] = $this->steps->incidentTasks(
                            $run,
                            $node,
                            $run['payload']['steps'][$nodeId],
                            $reason,
                            $detail,
                            $taskFolder,
                            $launcher,
                            false,
                        );
                    } catch (Throwable $error) {
                        error_log('process incident tasks: ' . $error->getMessage());
                    }
                }

                return $this->leave($run, $nodeId, ProcessTemplates::FAILED, $folder, $taskFolder, $launcher);
            }
        }

        return $this->block($run, $nodeId, $reason, $taskFolder, $launcher);
    }

    /** The run stops on this step; step owner and launcher hear why, in My tasks and by notice. */
    private function block(
        array $run,
        string $nodeId,
        string $reason,
        WorkFolderEntity $folder,
        UserEntity $launcher,
    ): array {
        $run['payload']['steps'][$nodeId]['status'] = 'blocked';
        $run['payload']['steps'][$nodeId]['reason'] = $reason;
        $from = (string) ($run['payload']['steps'][$nodeId]['stop']['from'] ?? '');
        if ($from !== '') {
            $run['payload']['steps'][$nodeId]['stop']['redo'] = self::doneSince($run['payload'], $from);
        }
        $detail = trim((string) ($run['payload']['steps'][$nodeId]['reason_detail'] ?? ''));
        $run['payload']['history'][] = [
            'node' => $nodeId,
            'port' => 'blocked',
            'reason' => $reason,
            'at' => ProcessClock::now(),
        ] + ($detail !== '' ? ['reason_detail' => $detail] : []);
        if ($reason === 'no_folder_access' && !empty($run['payload']['steps'][$nodeId]['missing_access'])) {
            return $this->alertMissingAccess(
                $run,
                $nodeId,
                $folder,
                $launcher,
                (array) $run['payload']['steps'][$nodeId]['missing_access'],
            );
        }
        $name = $run['payload']['name'];
        $node = $run['payload']['nodes'][$nodeId];
        $label = $node['label'];
        try {
            $line = $detail !== ''
                ? static fn (): string => __('The process “:name” stopped at “:step”: :reason', [
                    ':name' => $name, ':step' => $label, ':reason' => $detail,
                ])
                : static fn (): string => __('The process “:name” stopped at “:step”.', [
                    ':name' => $name, ':step' => $label,
                ]);
            $this->steps->tell($launcher, $folder, $line);
        } catch (Throwable $error) {
            error_log('process blocked notice: ' . $error->getMessage());
        }
        try {
            $incidentIds = $this->steps->incidentTasks(
                $run,
                $node,
                $run['payload']['steps'][$nodeId],
                $reason,
                $detail !== '' ? $detail : null,
                $folder,
                $launcher,
                true,
            );
            if ($incidentIds !== []) {
                $run['payload']['steps'][$nodeId]['incident_task_ids'] = $incidentIds;
            }
        } catch (Throwable $error) {
            error_log('process blocked incident tasks: ' . $error->getMessage());
        }

        return $run;
    }

    /**
     * The holders of the steps not yet done who cannot see the run's project.
     * A role named by a « Designate » step still to come is unknown here and matches nobody.
     *
     * @return list<array{id: string, name: string}>
     */
    private function missingAhead(array $run, WorkFolderEntity $taskFolder, UserEntity $launcher): array
    {
        $whos = [];
        foreach ((array) ($run['payload']['nodes'] ?? []) as $id => $node) {
            if (in_array($run['payload']['steps'][$id]['status'] ?? '', ['done', 'skipped', 'not_asked'], true)) {
                continue;
            }
            $config = (array) ($node['config'] ?? []);
            foreach ([
                $config['who'] ?? null,
                ...(($node['type'] ?? '') === 'approval' ? [] : (array) ($config['others'] ?? [])),
                ...(array) ($config['among'] ?? []),
            ] as $who) {
                if (is_array($who) && isset($who['type'], $who['id']) || (is_array($who) && ($who['type'] ?? '') === 'launcher')) {
                    $whos[] = $who;
                }
            }
        }

        return $whos === []
            ? []
            : $this->steps->missingAccess($whos, $taskFolder, $launcher, (array) ($run['payload']['roles'] ?? []));
    }

    /**
     * Alerts the launcher via an actionable task in « My tasks » (and bell/email) when a holder lacks project access.
     *
     * @param list<array{id: string, name: string}> $missing
     */
    private function alertMissingAccess(
        array $run,
        string $nodeId,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        array $missing,
    ): array {
        $node = $run['payload']['nodes'][$nodeId] ?? ['id' => $nodeId, 'label' => ''];
        try {
            // The alert names everyone the rest of the run needs: sharing once settles them all.
            $everyone = array_values(array_column(
                [...$this->missingAhead($run, $folder, $launcher), ...$missing],
                null,
                'id',
            ));
            $task = $this->steps->accessAlertTask($run, $node, $folder, $launcher, $everyone);
            $run['payload']['steps'][$nodeId]['access_task_id'] = (string) $task->getId();
        } catch (Throwable $error) {
            error_log('process access alert: ' . $error->getMessage());
        }

        return $run;
    }

    private static function status(array $run): string
    {
        $states = array_column($run['payload']['steps'], 'status');
        if (in_array('blocked', $states, true)) {
            return 'blocked';
        }

        return in_array('active', $states, true) ? 'active' : 'done';
    }
}
