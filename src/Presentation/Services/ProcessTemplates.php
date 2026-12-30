<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\MissionSchedule;
use AgentWork\Application\RoutineEvents;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Application\Services\Context\LocalTime;
use DateTimeImmutable;
use DateTimeZone;
use Presentation\Validation\ValidationException;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * A process (trou n°13): blocks drawn on a canvas and joined by arrows, kept as a `process` record.
 * Blocks: start, task (a person's task), agent, approval (yes / no), client (an awaited answer, from anyone named, yes / no),
 * choice (a person picks one of named answers, 05/11), designate (a person picks who does what follows: that
 * person becomes a role later blocks give their work to, 05/11), if (decides yes or no alone from an answer of
 * the form at launch, 07/11), notify, wait, end. Checked here before it is
 * saved, so a launched run never meets a broken drawing.
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.TooManyMethods)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 * @SuppressWarnings(PHPMD.ExcessiveClassLength)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) every kind of start and of block is checked in one place
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) drafts are read only by whoever draws them
 */
class ProcessTemplates
{
    public const KIND = 'process';
    public const TYPES = [
        'start', 'task', 'agent', 'approval', 'client', 'notify', 'wait', 'end', 'todo', 'choice', 'designate',
        'race', 'together', 'if', 'each', 'meeting', 'document', 'folder', 'present', 'milestone', 'ask', 'share',
        'action',
    ];
    /** The blocks a run may skip or leave out (08/11): those with one way on. */
    public const ADAPTIVE = ['task', 'meeting', 'document', 'present', 'agent', 'notify', 'wait', 'folder', 'action'];
    /**
     * « Meeting » and « Document » (08/11): a task given to a person, over once the folder gets a meeting
     * transcribed, or a document. A meeting held outside Portia ends it by hand; a document must come.
     */
    public const HELD = ['meeting' => RoutineEvents::MEETING, 'document' => RoutineEvents::FOLDER_DOCUMENT];
    /**
     * « For each » (08/11): the blocks of its « next » arrow, repeated for each item of a list answered at
     * launch, at the same time or one after the other; it goes on by « after » once they are all over.
     */
    public const EACH = 'each';
    public const EACH_MODES = ['together', 'one_by_one'];
    /** « If » (07/11): yes or no, decided alone from an answer of the form at launch. */
    public const IF = 'if';
    /** How « If » compares the answer: equal, different, greater, at least, less, at most, contains. */
    public const OPERATORS = ['=', '!=', '>', '>=', '<', '<=', 'has'];
    /**
     * « The first to come » (06/11): its arrows all start at once; the first block among them to end
     * goes on, the others close. Two waits racing, for example: a signed document, or seven days.
     */
    public const RACE = 'race';
    /**
     * « At the same time » (07/11): its arrows all start at once; it goes on by « after » once every
     * block they lead to, and all that follows them, is over.
     */
    public const TOGETHER = 'together';
    /** A block written as a tag the engine cannot run yet (05/11): kept, drawn in red, launching refused. */
    public const TODO = 'todo';
    public const FAILED = 'failed';
    private const WAIT_EVENTS = [
        RoutineEvents::FOLDER_DOCUMENT, RoutineEvents::MEETING, RoutineEvents::TASK_COMPLETED,
        RoutineEvents::FOLDER_CREATED,
    ];
    /** The events a process may start alone on (07/11): not a task completed, which processes make. */
    /** Starts alone on a date (08/11), once or every week or month, on the folder written. */
    public const SCHEDULE = 'schedule';
    /** When a process on a date starts, unless another hour is chosen (30/12). */
    public const START_TIME = '08:00';
    public const SCHEDULE_KIND = 'process_schedule';
    /** Started by a program at its call address (08/12), as n8n's webhook: a form, a site, another tool. */
    public const CALL = 'call';
    public const STARTS = [RoutineEvents::FOLDER_CREATED, RoutineEvents::FOLDER_DOCUMENT, RoutineEvents::MEETING];
    /** The blocks that answer yes or no: the only way a process may loop back. */
    public const GATES = ['approval', 'client', 'choice'];
    /** The blocks a person handles (essai 16/12): each keeps its consigne, read in its task and in the chat. */
    public const BRIEFED = [
        'task', 'meeting', 'document', 'present', 'approval', 'choice', 'client', 'designate', 'share', 'ask',
    ];
    /** A choice holds 2 to 8 named answers; an arrow leaves each by its port, option-0 to option-7. */
    public const CHOICE = 'choice';
    private const MAX_OPTIONS = 8;
    /** A designate step names the role its answer fills; later blocks may give their work to « role ». */
    public const DESIGNATE = 'designate';
    private const MAX_CANDIDATES = 12;
    public const APPROVAL_MODES = ['one', 'chain', 'all', 'first'];
    /** How a step given to a position assigns among its holders: everyone (default), or one balanced holder. */
    public const ASSIGN_MODES = ['all', 'one'];
    private const MAX_NODES = 60;
    /**
     * Never published (lot 5 of the redesign, 09/11/2026): kept as a draft only, out of the folders and of
     * what starts alone. A published process keeps its draft beside it, in `draft`, until « Publish ».
     */
    public const DRAFT = 'draft';
    /** What a draft keeps, unchecked: its words, cut to the lengths a published process allows. */
    private const DRAFT_TEXT = ['name' => 120, 'description' => 500, 'source' => 8000, 'then' => 64];
    private const DRAFT_LISTS = ['nodes', 'edges', 'launched_by', 'ask', 'phases'];
    private const DRAFT_BYTES = 200000;
    private const WHO = ['position', 'user', 'launcher', 'role'];
    /** The blocks a person answers with a task. */
    private const ANSWERED = [
        'task', 'approval', self::CHOICE, self::DESIGNATE, 'meeting', 'document', 'present', 'ask', 'share',
    ];

    public function __construct(private MissionStore $store)
    {
    }

    /**
     * The workspace's processes, newest first: those published, or with their drafts for whoever draws them.
     *
     * @return list<array<string, mixed>>
     */
    public function all(string $workspaceId, bool $drafts = false, string $ownDraftsOf = ''): array
    {
        $rows = [];
        foreach ($this->store->all(self::KIND, $workspaceId) as $row) {
            // 12/11: a member sees the drafts they started, never published yet, beside what is published.
            $own = self::mayEdit($row, $ownDraftsOf, false);
            if ($row['status'] === 'deleted' || (!$drafts && !$own && $row['status'] === self::DRAFT)) {
                continue;
            }
            $view = self::view($row) + ['editable' => $drafts || $own];
            if (!$drafts && !$own) {
                unset($view['draft']);
            }
            $rows[] = $view;
        }
        usort($rows, static fn (array $left, array $right): int => $right['updated_at'] <=> $left['updated_at']);

        return $rows;
    }

    /** A process; one never published only for whoever draws it ($drafts): a run never meets it. */
    public function get(string $processId, string $workspaceId, bool $drafts = false): array
    {
        try {
            $row = $this->store->get($processId, $workspaceId);
        } catch (Throwable $error) {
            throw new ValidationException(__('Unknown process.'), 'id', previous: $error);
        }
        if ($row['kind'] !== self::KIND || $row['status'] === 'deleted' || (!$drafts && $row['status'] === self::DRAFT)) {
            throw new ValidationException(__('Unknown process.'), 'id');
        }

        return $row;
    }

    /** Updates only the trigger (`starts`) configuration of an existing process without rewriting its graph. */
    public function updateStarts(string $processId, string $workspaceId, string $userId, ?array $starts): array
    {
        $row = $this->get($processId, $workspaceId, true);
        $normalized = $starts === null ? null : self::starts($starts);
        $row['payload']['starts'] = $normalized;
        $row['payload']['updated_by'] = $userId;
        if (isset($row['payload']['draft']) && is_array($row['payload']['draft'])) {
            $row['payload']['draft']['starts'] = $normalized;
        }
        $row = $this->store->save($row);
        if ($row['status'] !== self::DRAFT) {
            $this->schedule($row);
        }

        return self::view($row);
    }

    /** Publishes a process (« Publish », 09/11): checked whole; its draft is then the version runs use. */
    public function save(string $workspaceId, string $userId, array $input, string $key = ''): array
    {
        $payload = self::publishable($input) + ['published_at' => time()];
        if (!empty($input['id'])) {
            $row = $this->get((string) $input['id'], $workspaceId, true);
            $kept = (array) ($row['payload']['starts'] ?? []);
            $sameHour = ($kept['event'] ?? '') === self::SCHEDULE
                && ($kept['time'] ?? self::START_TIME) === ($payload['starts']['time'] ?? null);
            if ($sameHour) {
                // Changed by someone elsewhere, its hour left as it was: it stays the hour of whoever chose it.
                $payload['starts']['timezone'] = $kept['timezone'] ?? 'UTC';
            }
            $row['payload'] = $payload + ['updated_by' => $userId];
            $row['status'] = 'active';
            $row = $this->store->save($row);
            $this->schedule($row);

            return self::view($row);
        }
        // A key given (28/12): the same request sent twice publishes one process.
        $key = 'process:' . ($key !== '' ? $key : bin2hex(random_bytes(8)));
        $row = $this->store->create(self::KIND, $workspaceId, $userId, $key, $payload, null, 'active');
        $this->schedule($row);

        return self::view($row);
    }

    /**
     * The draft (09/11), kept at each change while the process is drawn, checked only once published. A
     * process never published is made a draft record; a published one keeps running its published version.
     */
    public function saveDraft(string $workspaceId, string $userId, array $input): array
    {
        $draft = self::draft($input) + ['saved_at' => time(), 'saved_by' => $userId];
        if (!empty($input['id'])) {
            $row = $this->get((string) $input['id'], $workspaceId, true);
            $row['payload']['draft'] = $draft;
            if ($row['status'] === self::DRAFT) {
                $row['payload']['name'] = $draft['name'];
                $row['payload']['description'] = $draft['description'];
            }

            return self::view($this->store->save($row));
        }
        $payload = ['name' => $draft['name'], 'description' => $draft['description'], 'nodes' => [], 'edges' => [], 'draft' => $draft];
        $key = 'process:' . bin2hex(random_bytes(8));

        return self::view($this->store->create(self::KIND, $workspaceId, $userId, $key, $payload, null, self::DRAFT));
    }

    /** A draft as kept: its words cut to length, its lists as lists, nothing else checked. */
    public static function draft(array $input): array
    {
        $draft = [];
        foreach (self::DRAFT_TEXT as $key => $length) {
            $draft[$key] = mb_substr(is_scalar($input[$key] ?? null) ? trim((string) $input[$key]) : '', 0, $length);
        }
        foreach (self::DRAFT_LISTS as $key) {
            $draft[$key] = is_array($input[$key] ?? null) ? array_values($input[$key]) : [];
        }
        $draft['starts'] = is_array($input['starts'] ?? null) ? $input['starts'] : null;
        $draft['working_days'] = ($input['working_days'] ?? false) === true;
        if (count($draft['nodes']) > self::MAX_NODES || strlen((string) json_encode($draft)) > self::DRAFT_BYTES) {
            throw new ValidationException(__('The process is too large: :count blocks at most.', [':count' => self::MAX_NODES]), 'nodes');
        }

        return $draft;
    }

    public function delete(string $processId, string $workspaceId): void
    {
        $row = $this->get($processId, $workspaceId, true);
        $row['status'] = 'deleted';
        $this->store->save($row);
    }

    /** Whether a process still holds blocks not built yet: it is kept, but not launched. */
    public static function hasTodo(array $process): bool
    {
        return in_array(self::TODO, array_column($process['nodes'] ?? [], 'type'), true);
    }

    public static function view(array $row): array
    {
        $payload = $row['payload'];
        if (is_array($payload['starts'] ?? null) && array_key_exists('folder_type', $payload['starts'])) {
            $payload['starts']['folder_type'] = self::folderType($payload['starts']);
        }

        return ['id' => $row['id'], 'updated_at' => (int) $row['updated_at'], 'published' => ($row['status'] ?? '') !== self::DRAFT]
            + $payload;
    }

    /**
     * Who may change a process (12/11): the workspace's managers, and a member for the draft they
     * started as long as it was never published. Publishing stays the managers'.
     */
    public static function mayEdit(array $row, string $userId, bool $manages): bool
    {
        return $manages
            || (($row['status'] ?? '') === self::DRAFT && $userId !== '' && ($row['owner_id'] ?? '') === $userId);
    }

    /** The drawing as it will be kept, or a ValidationException that says what to fix. */
    public static function checked(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ValidationException(__('Give the process a name.'), 'name');
        }
        $nodes = self::nodes(is_array($input['nodes'] ?? null) ? $input['nodes'] : []);
        self::assertRoles($nodes);
        $ask = self::questions($input['ask'] ?? null);
        self::assertConditions($nodes, $ask);
        $edges = self::edges(is_array($input['edges'] ?? null) ? $input['edges'] : [], $nodes);
        self::assertShape($nodes, $edges);
        $then = mb_substr(trim((string) ($input['then'] ?? '')), 0, 64);

        return [
            'name' => $name,
            'description' => mb_substr(trim((string) ($input['description'] ?? '')), 0, 500),
            'nodes' => array_values($nodes),
            'edges' => $edges,
            // The text it was written from (05/11), while the drawing still matches it.
            'source' => mb_substr((string) ($input['source'] ?? ''), 0, 8000),
            // The head of the process (07/11): who may launch it (nobody named: everyone), and the process
            // that starts on its own once this one reaches its end.
            'launched_by' => self::launchers($input['launched_by'] ?? null),
            'then' => $then === (string) ($input['id'] ?? '') ? '' : $then,
            // The form filled at launch (07/11): its answers fill the {information} of the blocks.
            'ask' => $ask,
            // Starts alone (07/11): on an event of a folder, launched on that folder.
            'starts' => self::starts($input['starts'] ?? null),
            // Deadlines counted in working days (11/11): Saturdays and Sundays skipped.
            'working_days' => ($input['working_days'] ?? false) === true,
            // A deadline for a whole phase (08/11), and who is told once it is late.
            'phases' => self::phases($input['phases'] ?? null, $nodes),
        ];
    }

    /**
     * What starts the process alone (07/11): a folder created (a Projet, or any folder), a document added
     * to a folder, a meeting transcribed. Nothing: it is launched by hand.
     *
     * @return array{event: string, folder_type: string}|null
     */
    public static function starts(mixed $starts): ?array
    {
        $event = is_array($starts) ? (string) ($starts['event'] ?? '') : '';
        if ($event === self::SCHEDULE) {
            return self::scheduled($starts);
        }
        if ($event === self::CALL) {
            return self::calledStarts($starts);
        }
        if (!in_array($event, self::STARTS, true)) {
            return null;
        }
        // Only in one folder (08/11): « RH / Fiches de poste », its names from the top, as they are shown.
        $inside = mb_substr(trim((string) ($starts['in'] ?? ''), " \t\n/"), 0, 120);

        return ['event' => $event, 'folder_type' => self::folderType($starts)]
            + ($inside === '' ? [] : ['in' => $inside]);
    }

    /**
     * Universal incoming webhook / call trigger (PR A):
     * supports either a fixed existing folder (`target_mode = 'fixed'`) or creating a new Project per event
     * (`target_mode = 'create_project'`, named with `project_name`), flexible auth (`token` | `hmac` | `either`),
     * deterministic JSON dot-path mapping (`mapping`), and optional AI extraction fallback (`ai_fallback`).
     *
     * @param array<string, mixed> $starts
     * @return array<string, mixed>
     */
    private static function calledStarts(array $starts): array
    {
        $targetMode = is_scalar($starts['target_mode'] ?? null) ? (string) $starts['target_mode'] : 'fixed';
        if (!in_array($targetMode, ['fixed', 'create_project'], true)) {
            $targetMode = 'fixed';
        }
        $rawFolder = is_scalar($starts['on'] ?? null) ? (string) $starts['on'] : '';
        $folder = mb_substr(trim($rawFolder, " \t\n/"), 0, 120);
        if ($targetMode === 'fixed' && $folder === '') {
            throw new ValidationException(__('Say the folder the process starts on when it is called.'), 'starts');
        }
        $rawProjectName = is_scalar($starts['project_name'] ?? null) ? (string) $starts['project_name'] : '';
        $projectName = mb_substr(trim($rawProjectName), 0, 120);
        $authMode = is_scalar($starts['auth_mode'] ?? null) ? (string) $starts['auth_mode'] : 'token';
        if (!in_array($authMode, ['token', 'hmac', 'either'], true)) {
            $authMode = 'token';
        }
        $mapping = [];
        if (is_array($starts['mapping'] ?? null)) {
            foreach ($starts['mapping'] as $label => $path) {
                if (count($mapping) >= 50) {
                    break;
                }
                if (!is_scalar($label) || !is_scalar($path)) {
                    continue;
                }
                $cleanLabel = mb_substr(trim((string) $label), 0, 120);
                $cleanPath = mb_substr(trim((string) $path), 0, 200);
                if ($cleanLabel !== '' && $cleanPath !== '') {
                    $mapping[$cleanLabel] = $cleanPath;
                }
            }
        }
        $out = [
            'event' => self::CALL,
            'folder_type' => '',
            'on' => $folder,
        ];
        if ($targetMode !== 'fixed') {
            $out['target_mode'] = $targetMode;
        }
        if ($targetMode === 'create_project' && $projectName !== '') {
            $out['project_name'] = $projectName;
        }
        if ($authMode !== 'token') {
            $out['auth_mode'] = $authMode;
        }
        if ($mapping !== []) {
            $out['mapping'] = $mapping;
        }
        if (($starts['ai_fallback'] ?? false) === true) {
            $out['ai_fallback'] = true;
        }

        return $out;
    }

    /**
     * « Le 01/12/2026 à 14:30, sur RH / Paie », « chaque mois à partir du … » (08/11): the date, the hour where the
     * person is (30/12), the rhythm, the folder.
     *
     * @SuppressWarnings(PHPMD.StaticAccess) LocalTime only knows the names of the time zones
     */
    private static function scheduled(array $starts): array
    {
        $date = (string) ($starts['at'] ?? '');
        $folder = mb_substr(trim((string) ($starts['on'] ?? ''), " \t\n/"), 0, 120);
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $part) === 1
            && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
        if (!$valid || $folder === '') {
            throw new ValidationException(__('Say the date and the folder the process starts on.'), 'starts');
        }
        $every = in_array($starts['every'] ?? '', ['week', 'month'], true) ? $starts['every'] : '';
        $time = $starts['time'] ?? self::START_TIME;
        if (!is_string($time) || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) !== 1) {
            throw new ValidationException(__('Write the start time as 14:30.'), 'starts');
        }

        return [
            'event' => self::SCHEDULE, 'folder_type' => '', 'at' => $date, 'time' => $time, 'every' => $every,
            'on' => $folder, 'timezone' => LocalTime::zone($starts['timezone'] ?? null) ?? 'UTC',
        ];
    }

    /**
     * The next launch of a schedule (08/11): its date at its hour, then each week or month, never in the past. One
     * saved before the hour could be chosen (30/12) keeps 8 a.m., UTC. The 31st is the last day of a shorter month.
     *
     * @SuppressWarnings(PHPMD.StaticAccess) MissionSchedule is the schedules' own arithmetic
     */
    public static function nextLaunch(array $starts, int $after): ?int
    {
        $zone = $starts['timezone'] ?? 'UTC';
        $clock = ($starts['time'] ?? self::START_TIME) . ':00';
        $when = (new DateTimeImmutable($starts['at'] . ' ' . $clock, new DateTimeZone($zone)))->getTimestamp();
        if ($starts['every'] === '') {
            return $when > $after ? $when : null;
        }
        $month = $starts['every'] === 'month' ? ['every' => 1, 'day' => (int) substr($starts['at'], 8)] : null;
        while ($when <= $after) {
            $when = MissionSchedule::next($when, 7 * 86400, $zone, $clock, null, $month);
        }

        return $when;
    }

    /** The record the cron reads to launch a process on its date (08/11): kept in step with the process. */
    private function schedule(array $row): void
    {
        $starts = $row['payload']['starts'] ?? null;
        $wanted = is_array($starts) && ($starts['event'] ?? '') === self::SCHEDULE;
        foreach ($this->store->list(self::SCHEDULE_KIND, $row['workspace_id'], null, 500) as $record) {
            if (($record['payload']['process_id'] ?? '') === $row['id'] && $record['status'] !== 'done') {
                $record['status'] = 'done';
                $this->store->save($record);
            }
        }
        $next = $wanted ? self::nextLaunch($starts, time() - 60) : null;
        if ($next === null) {
            return;
        }
        $key = 'process-schedule:' . $row['id'] . ':' . bin2hex(random_bytes(4));
        $record = $this->store->create(
            self::SCHEDULE_KIND,
            $row['workspace_id'],
            $row['owner_id'],
            $key,
            ['process_id' => $row['id'], 'starts' => $starts],
            null,
            'pending',
        );
        $record['next_at'] = $next;
        $this->store->save($record);
    }

    /** @return list<array{name: string, due_days: int, late_who?: array}> the phases with a deadline */
    public static function phases(mixed $phases, array $nodes): array
    {
        $named = [];
        foreach ($nodes as $node) {
            $name = trim((string) ($node['config']['phase'] ?? ''));
            if ($name !== '') {
                $named[mb_strtolower($name)] = $name;
            }
        }
        $kept = [];
        foreach (array_slice(is_array($phases) ? $phases : [], 0, 20) as $phase) {
            $key = mb_strtolower(trim((string) ($phase['name'] ?? '')));
            $due = max(0, min(365, (int) ($phase['due_days'] ?? 0)));
            if ($due === 0 || !isset($named[$key]) || isset($kept[$key])) {
                continue;
            }
            $kept[$key] = ['name' => $named[$key], 'due_days' => $due]
                + (empty($phase['late_who']) ? [] : ['late_who' => self::who($phase['late_who'], $named[$key])]);
        }

        return array_values($kept);
    }

    /**
     * Which folders a « folder created » start listens to: « top » for a Projet only (at the top or in a team),
     * empty for any. Lot 1 of « Projets » (18/11): a start saved as « a client » is read as « a Projet », one
     * saved as « a project » as any folder, so no stored process needs rewriting.
     */
    public static function folderType(mixed $starts): string
    {
        $type = is_array($starts) ? (string) ($starts['folder_type'] ?? '') : '';

        return in_array($type, ['top', 'client'], true) ? 'top' : '';
    }

    /** Whether a process that starts alone starts on this event of this folder (07/11, 08/11). */
    public static function startsOn(mixed $starts, string $event, WorkFolderEntity $folder): bool
    {
        return is_array($starts) && ($starts['event'] ?? '') === $event
            && (self::folderType($starts) === '' || $folder->isProjet())
            && self::inside($folder, (string) ($starts['in'] ?? ''), $event === RoutineEvents::FOLDER_CREATED);
    }

    /**
     * Whether the event happened in the folder written (08/11): « RH / Fiches de poste » met along the names
     * from the top, there or above. A folder created is « in » its parents only. Nothing written: anywhere.
     */
    private static function inside(WorkFolderEntity $folder, string $path, bool $created): bool
    {
        $wanted = array_values(array_filter(array_map(
            static fn (string $name): string => mb_strtolower(trim($name)),
            explode('/', $path),
        )));
        $chain = array_map(
            static fn (WorkFolderEntity $one): string => mb_strtolower(trim($one->getName())),
            $created ? $folder->getAncestors() : [...$folder->getAncestors(), $folder],
        );
        $length = count($wanted);
        $last = count($chain) - $length;
        for ($from = 0; $length > 0 && $from <= $last; ++$from) {
            if (array_slice($chain, $from, $length) === $wanted) {
                return true;
            }
        }

        return $length === 0;
    }

    /** @return list<array{label: string, type: string}> up to 12 questions, each label once */
    public static function questions(mixed $asked): array
    {
        $kept = [];
        foreach (array_slice(is_array($asked) ? $asked : [], 0, 12) as $question) {
            $label = is_array($question) ? mb_substr(trim((string) ($question['label'] ?? '')), 0, 60) : '';
            $type = is_array($question) ? (string) ($question['type'] ?? '') : '';
            // A list of choices (11/11): answers that compare from one folder to the next. Fewer than two
            // choices is no list: the question takes words.
            $options = $type === 'choice' ? self::choices($question['options'] ?? null) : [];
            $type = match (true) {
                $type === 'yesno' => 'yesno',
                // A date (11/11): picked on a calendar, so that folders sort by it.
                $type === 'date' => 'date',
                count($options) >= 2 => 'choice',
                default => 'text',
            };
            if ($label !== '' && !isset($kept[mb_strtolower($label)])) {
                $kept[mb_strtolower($label)] = ['label' => $label, 'type' => $type]
                    + ($type === 'choice' ? ['options' => $options] : []);
            }
        }

        return array_values($kept);
    }

    /** @return list<string> the choices of a question, each once, forty at most */
    private static function choices(mixed $options): array
    {
        $kept = [];
        foreach (is_array($options) ? $options : [] as $option) {
            $option = is_scalar($option) ? mb_substr(trim((string) $option), 0, 60) : '';
            if ($option !== '') {
                $kept[mb_strtolower($option)] ??= $option;
            }
        }

        return array_slice(array_values($kept), 0, 40);
    }

    /** @return list<array{type: string, id: string}> positions or members, each once */
    private static function launchers(mixed $whos): array
    {
        $kept = [];
        foreach (is_array($whos) ? $whos : [] as $who) {
            $type = is_array($who) ? (string) ($who['type'] ?? '') : '';
            $whoId = is_array($who) ? trim((string) ($who['id'] ?? '')) : '';
            if (in_array($type, ['position', 'user'], true) && $whoId !== '') {
                $kept[$type . ':' . $whoId] = ['type' => $type, 'id' => $whoId];
            }
        }

        return array_values($kept);
    }

    /** @return array<string, array<string, mixed>> */
    private static function nodes(array $input): array
    {
        if (count($input) > self::MAX_NODES) {
            throw new ValidationException(__('A process holds at most 60 blocks.'), 'nodes');
        }
        $nodes = [];
        foreach ($input as $node) {
            $node = (array) $node;
            $nodeId = (string) ($node['id'] ?? '');
            $type = (string) ($node['type'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $nodeId) || !in_array($type, self::TYPES, true)) {
                throw new ValidationException(__('A block is not valid.'), 'nodes');
            }
            $label = mb_substr(trim((string) ($node['label'] ?? '')), 0, 120);
            $config = self::config($type, is_array($node['config'] ?? null) ? $node['config'] : [], $label);
            // « If » is named by its condition, as it is written in the text.
            $label = $type === self::IF ? self::condition($config) : $label;
            $label = $type === self::EACH ? '{' . $config['list'] . '}' : $label;
            $nodes[$nodeId] = [
                'id' => $nodeId, 'type' => $type, 'label' => $label, 'config' => $config,
                'x' => (float) ($node['x'] ?? 0), 'y' => (float) ($node['y'] ?? 0),
            ];
        }

        return $nodes;
    }

    private static function config(string $type, array $config, string $label): array
    {
        // The phase it belongs to (07/11): a name shared by the blocks it groups.
        $phase = $type === 'start' ? '' : mb_substr(trim((string) ($config['phase'] ?? '')), 0, 60);

        // A consigne (essai 16/12): what the person does at this step. Only a task kept one, the other blocks
        // dropped it in silence, and the run's people and Portia saw nothing but the step's title.
        $said = in_array($type, self::BRIEFED, true)
            ? mb_substr(trim((string) ($config['message'] ?? '')), 0, 4000)
            : '';

        return self::block($type, $config, $label) + self::followUps($type, $config, $label)
            + ($said === '' ? [] : ['message' => $said])
            + ($phase === '' ? [] : ['phase' => $phase]);
    }

    /**
     * What a block does besides its own work (06/11): a reminder every few days while it waits, someone
     * told once it is late, and the people never given it (« forbidden »). Only the settings given are kept.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    private static function followUps(string $type, array $config, string $label): array
    {
        $kept = [];
        // « Optional » (skipped by hand) and « on demand » (left out unless asked for), 08/11.
        if (in_array($type, self::ADAPTIVE, true)) {
            $kept += array_filter(['optional' => !empty($config['optional']), 'on_demand' => !empty($config['on_demand'])]);
            // « Opens when » (08/11): the step waits for an event of the folder before its work starts.
            $when = (string) ($config['when'] ?? '');
            if (in_array($when, self::WAIT_EVENTS, true)) {
                $kept['when'] = $when;
            }
        }
        if (in_array($type, [...self::ANSWERED, 'wait', 'client'], true)) {
            $days = max(0, min(30, (int) ($config['remind_days'] ?? 0)));
            // A rhythm (11/11): the days between two reminders, one after each, then no more.
            $plan = array_slice(array_values(array_filter(
                array_map(static fn (mixed $one): int => max(0, min(365, (int) $one)), (array) ($config['remind_plan'] ?? [])),
            )), 0, 6);
            if ($plan !== []) {
                $kept['remind_plan'] = $plan;
                if (!empty($config['remind_who'])) {
                    $kept['remind_who'] = self::who($config['remind_who'], $label);
                }
            } elseif ($days > 0) {
                $kept['remind_days'] = $days;
                if (!empty($config['remind_who'])) {
                    $kept['remind_who'] = self::who($config['remind_who'], $label);
                }
            }
        }
        $due = (int) ($config['due_days'] ?? 0);
        if (in_array($type, [...self::ANSWERED, 'client'], true) && !empty($config['late_who']) && $due > 0) {
            $kept['late_who'] = self::who($config['late_who'], $label);
        }
        if (in_array($type, self::ANSWERED, true) && !empty($config['forbidden'])) {
            $kept['forbidden'] = array_values(array_unique(array_map(
                static fn (mixed $who): array => self::who($who, $label),
                array_slice((array) $config['forbidden'], 0, self::MAX_CANDIDATES),
            ), SORT_REGULAR));
        }
        if (in_array($type, self::ANSWERED, true) && in_array($config['assign'] ?? null, self::ASSIGN_MODES, true)) {
            $kept['assign'] = $config['assign'];
        }

        return $kept;
    }

    private static function block(string $type, array $config, string $label): array
    {
        return match ($type) {
            // Several people (07/11): a task for each of them.
            'task', 'meeting', 'document', 'present' => ['who' => self::who($config['who'] ?? null, $label)]
                + ['due_days' => max(0, min(365, (int) ($config['due_days'] ?? 0)))]
                // A message to send (11/11): written in the task, ready to copy, its {questions} answered.
                // « Meeting » on a date (08/11): so many days after the block starts, at an hour.
                + ($type === 'meeting' && isset($config['meet']['days'])
                    ? ['meet' => [
                        'days' => max(0, min(60, (int) $config['meet']['days'])),
                        'hour' => max(0, min(23, (int) ($config['meet']['hour'] ?? 10))),
                    ]]
                    : [])
                // « Document » from an Editor model (08/11): its key, or its title as written in a tag.
                + ($type === 'document' && trim((string) ($config['template'] ?? '')) !== ''
                    ? ['template' => mb_substr(trim((string) $config['template']), 0, 80)]
                    : [])
                + self::others($config, $label),
            'approval' => self::approvalConfig($config, $label),
            'client' => self::clientConfig($config, $label),
            // « Ask » (08/11): questions answered on the way, by a person, like those of the start.
            'ask' => self::askConfig($config, $label),
            'folder' => self::folderConfig($config, $label),
            self::CHOICE => self::choiceConfig($config, $label),
            self::DESIGNATE => self::designateConfig($config, $label),
            'share' => self::shareConfig($config, $label),
            self::IF => self::ifConfig($config),
            self::EACH => self::eachConfig($config),
            'agent' => self::agentConfig($config, $label),
            'action' => self::actionConfig($config, $label),
            'notify' => [
                'who' => self::who($config['who'] ?? null, $label),
                'message' => mb_substr(trim((string) ($config['message'] ?? '')), 0, 1000),
            ] + self::others($config, $label),
            'wait' => self::waitConfig($config, $label),
            self::TODO => [
                'title' => mb_substr(trim((string) ($config['title'] ?? '')), 0, 60),
                'tag' => mb_substr((string) ($config['tag'] ?? ''), 0, 2000),
                'why' => mb_substr((string) ($config['why'] ?? ''), 0, 300),
            ],
            default => [],
        };
    }

    /** The other people a block tells (06/11), each once and never « who » again; only when there are any. */
    private static function others(array $config, string $label): array
    {
        $who = self::who($config['who'] ?? null, $label);
        $others = [];
        foreach (array_slice((array) ($config['others'] ?? []), 0, self::MAX_CANDIDATES - 1) as $other) {
            $other = self::who($other, $label);
            if ($other !== $who && !in_array($other, $others, true)) {
                $others[] = $other;
            }
        }

        return $others === [] ? [] : ['others' => $others];
    }

    private static function who(mixed $who, string $label): array
    {
        $who = is_array($who) ? $who : [];
        $type = (string) ($who['type'] ?? '');
        if (!in_array($type, self::WHO, true) || ($type !== 'launcher' && trim((string) ($who['id'] ?? '')) === '')) {
            throw new ValidationException(__('Choose who handles “:label”.', [':label' => $label]), 'nodes');
        }

        return ['type' => $type, 'id' => $type === 'launcher' ? null : (string) $who['id']];
    }

    /**
     * An approval by one person, or by several (06/11): « chain » one after the other, « all » at once
     * (yes when everyone said yes), « first » at once (the first answer decides). The others follow « who ».
     */
    private static function approvalConfig(array $config, string $label): array
    {
        $who = self::who($config['who'] ?? null, $label);
        $mode = in_array($config['mode'] ?? null, self::APPROVAL_MODES, true) ? $config['mode'] : 'one';
        $others = [];
        $listed = $mode === 'one' ? [] : array_slice((array) ($config['others'] ?? []), 0, self::MAX_CANDIDATES - 1);
        foreach ($listed as $other) {
            $other = self::who($other, $label);
            if ($other !== $who && !in_array($other, $others, true)) {
                $others[] = $other;
            }
        }

        return [
            'who' => $who, 'due_days' => max(0, min(365, (int) ($config['due_days'] ?? 0))),
            'mode' => $mode, 'others' => $others,
        ];
    }

    /**
     * « Share out » (11/11): a person hands tasks to people chosen on the way. « Among » narrows whom they
     * may choose; nobody named, anyone who works on the folder.
     */
    private static function shareConfig(array $config, string $label): array
    {
        $among = [];
        foreach (array_slice((array) ($config['among'] ?? []), 0, self::MAX_CANDIDATES) as $who) {
            $who = self::who($who, $label);
            if (!in_array($who, $among, true)) {
                $among[] = $who;
            }
        }

        return [
            'who' => self::who($config['who'] ?? null, $label),
            'due_days' => max(0, min(365, (int) ($config['due_days'] ?? 0))),
            'among' => $among,
        ];
    }

    private static function designateConfig(array $config, string $label): array
    {
        $among = [];
        foreach (array_slice((array) ($config['among'] ?? []), 0, self::MAX_CANDIDATES) as $who) {
            $who = self::who($who, $label);
            if ($who['type'] !== 'role' && !in_array($who, $among, true)) {
                $among[] = $who;
            }
        }
        if ($among === []) {
            throw new ValidationException(__('Say among whom “:label” chooses.', [':label' => $label]), 'nodes');
        }
        $becomes = mb_substr(trim(ltrim(trim((string) ($config['becomes'] ?? '')), '@')), 0, 60);
        if ($becomes === '') {
            throw new ValidationException(__('Name the role “:label” gives.', [':label' => $label]), 'nodes');
        }

        return [
            'who' => self::who($config['who'] ?? null, $label),
            'due_days' => max(0, min(365, (int) ($config['due_days'] ?? 0))),
            'among' => $among,
            'becomes' => $becomes,
        ] + self::others($config, $label);
    }

    private static function ifConfig(array $config): array
    {
        $question = mb_substr(trim((string) ($config['question'] ?? ''), " \t\n{}"), 0, 60);
        if ($question === '') {
            throw new ValidationException(__('Choose the answer an « If » block checks.'), 'nodes');
        }
        $operator = in_array($config['op'] ?? null, self::OPERATORS, true) ? $config['op'] : '=';
        $value = mb_substr(trim((string) ($config['value'] ?? '')), 0, 200);

        return ['question' => $question, 'op' => $operator, 'value' => $value];
    }

    private static function eachConfig(array $config): array
    {
        $list = mb_substr(trim((string) ($config['list'] ?? ''), " \t\n{}"), 0, 60);
        if ($list === '') {
            throw new ValidationException(__('Choose the list a « For each » block goes through.'), 'nodes');
        }
        $mode = in_array($config['mode'] ?? null, self::EACH_MODES, true) ? $config['mode'] : 'together';
        // Goes on once so many items are over (08/11), the others closed; 0: once all of them are.
        $enough = max(0, min(20, (int) ($config['enough'] ?? 0)));

        return ['list' => $list, 'mode' => $mode] + ($enough > 0 ? ['enough' => $enough] : []);
    }

    /** « {digital} = oui »: the condition of an « If » block, in words. */
    public static function condition(array $config): string
    {
        $operator = ['!=' => '≠', '>=' => '≥', '<=' => '≤', 'has' => __('contains')][$config['op']] ?? $config['op'];

        return mb_substr(trim('{' . $config['question'] . '} ' . $operator . ' ' . $config['value']), 0, 120);
    }

    /**
     * An « If » block checks an answer of the form at launch: one that is asked.
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    private static function assertConditions(array $nodes, array $ask): void
    {
        // The questions of the start, those asked on the way (08/11), and what an Agent hands on (07/12).
        foreach ($nodes as $node) {
            if ($node['type'] === 'ask') {
                $ask = [...$ask, ...$node['config']['questions']];
            }
            if (in_array($node['type'], ['agent', 'action'], true)) {
                $ask = [...$ask, ...($node['config']['gives'] ?? [])];
            }
        }
        $asked = array_map(static fn (array $question): string => ProcessTags::plain($question['label']), $ask);
        foreach ($nodes as $node) {
            $question = match ($node['type']) {
                self::IF => ProcessTags::plain($node['config']['question']),
                self::EACH => ProcessTags::plain($node['config']['list']),
                default => null,
            };
            if ($question !== null && !in_array($question, $asked, true)) {
                $message = __('“:question” is not asked at launch: add it to the form of the start.', [
                    ':question' => $node['config']['question'] ?? $node['config']['list'],
                ]);
                throw new ValidationException($message, 'nodes');
            }
        }
    }

    /** A field of an action names only what the process gives (28/12): any other would stop it, or leave as written. */
    public static function publishable(array $input): array
    {
        $process = self::checked($input);
        foreach ($process['nodes'] as $node) {
            $arguments = (array) ($node['config']['arguments'] ?? []);
            foreach (ProcessValues::unknown($arguments, $process['ask'], $process['nodes']) as $field => $names) {
                throw new ValidationException($node['label'] . ' : ' . (new ProcessActionException('unknown', [
                    'field' => (string) $field, 'name' => $names[0],
                ]))->getMessage(), 'nodes');
            }
        }

        return $process;
    }

    /** A block given to a role needs a Designate block that names it. */
    private static function assertRoles(array $nodes): void
    {
        $roles = [];
        foreach ($nodes as $node) {
            if ($node['type'] === self::DESIGNATE) {
                $roles[] = mb_strtolower($node['config']['becomes']);
            }
        }
        foreach ($nodes as $node) {
            $config = $node['config'];
            $named = [$config['who'] ?? null, $config['late_who'] ?? null, $config['remind_who'] ?? null];
            foreach ([...$named, ...($config['others'] ?? []), ...($config['forbidden'] ?? [])] as $who) {
                if (($who['type'] ?? '') === 'role' && !in_array(mb_strtolower((string) $who['id']), $roles, true)) {
                    $message = __('No Designate block gives the role “:role”.', [':role' => $who['id']]);
                    throw new ValidationException($message, 'nodes');
                }
            }
        }
    }

    private static function choiceConfig(array $config, string $label): array
    {
        $options = [];
        foreach (array_slice((array) ($config['options'] ?? []), 0, self::MAX_OPTIONS) as $option) {
            $option = mb_substr(trim((string) $option), 0, 60);
            if ($option !== '' && !in_array($option, $options, true)) {
                $options[] = $option;
            }
        }
        if (count($options) < 2) {
            throw new ValidationException(__('Give “:label” at least two answers.', [':label' => $label]), 'nodes');
        }

        return [
            'who' => self::who($config['who'] ?? null, $label),
            'due_days' => max(0, min(365, (int) ($config['due_days'] ?? 0))),
            'options' => $options,
        ] + self::others($config, $label);
    }

    /** The ports an arrow may leave a block by. */
    private static function ports(array $node): array
    {
        return match (true) {
            $node['type'] === self::CHOICE => array_map(
                static fn (int $index): string => 'option-' . $index,
                array_keys($node['config']['options']),
            ),
            // The client may also refuse (11/11): a third way, followed only when one is drawn.
            $node['type'] === 'client' => ['yes', 'no', 'refused'],
            in_array($node['type'], [...self::GATES, self::IF], true) => ['yes', 'no'],
            in_array($node['type'], [self::TOGETHER, self::EACH], true) => ['next', 'after'],
            default => ['next'],
        };
    }

    /**
     * The client's answer (08/11): awaited « due_days » at most; past it, « silent » says the way on
     * (« yes » or « no »), or nothing and it keeps waiting while « late_who » is told.
     */
    private static function clientConfig(array $config, string $label = ''): array
    {
        // Whose answer it is (19/11): anyone the process names, « the client » being only one of them.
        $from = mb_substr(trim((string) ($config['from'] ?? '')), 0, 60);
        $named = $from === '' ? [] : ['from' => $from];
        $who = !empty($config['who']) ? ['who' => self::who($config['who'], $label)] : [];
        $due = max(0, min(365, (int) ($config['due_days'] ?? 0)));
        if ($due === 0) {
            return $named + $who;
        }
        $silent = (string) ($config['silent'] ?? '');

        return $named + $who + ['due_days' => $due] + (in_array($silent, ['yes', 'no', 'refused'], true) ? ['silent' => $silent] : []);
    }

    private static function askConfig(array $config, string $label): array
    {
        $questions = self::questions($config['questions'] ?? null);
        if ($questions === []) {
            throw new ValidationException(__('Write the questions “:label” asks.', [':label' => $label]), 'nodes');
        }

        return [
            'who' => self::who($config['who'] ?? null, $label),
            'due_days' => max(0, min(365, (int) ($config['due_days'] ?? 0))),
            'questions' => $questions,
        ];
    }

    /** « Folder » (08/11): the subfolders to make in the folder, and the team to put it in; the folder it opens (08/12). */
    private static function folderConfig(array $config, string $label): array
    {
        $subfolders = [];
        foreach (array_slice((array) ($config['subfolders'] ?? []), 0, self::MAX_CANDIDATES) as $name) {
            $name = mb_substr(trim((string) $name), 0, 60);
            if ($name !== '' && !in_array(mb_strtolower($name), array_map('mb_strtolower', $subfolders), true)) {
                $subfolders[] = $name;
            }
        }
        $team = mb_substr(trim((string) ($config['team'] ?? '')), 0, 60);
        $name = mb_substr(trim((string) ($config['name'] ?? '')), 0, 120);
        if ($subfolders === [] && $team === '' && $name === '') {
            throw new ValidationException(__('Say what “:label” does to the folder.', [':label' => $label]), 'nodes');
        }

        return ['subfolders' => $subfolders, 'team' => $team] + ($name === '' ? [] : ['name' => $name]);
    }

    private static function agentConfig(array $config, string $label): array
    {
        $agentId = trim((string) ($config['agent_id'] ?? ''));
        $prompt = trim((string) ($config['prompt'] ?? ''));
        if ($agentId === '' || $prompt === '') {
            $message = __('Choose the Agent and its instruction for “:label”.', [':label' => $label]);
            throw new ValidationException($message, 'nodes');
        }
        $cap = (float) ($config['credit_cap'] ?? 0);
        // What it hands to the blocks after it (verrou 2, 07/12): read like answers given on the way.
        $gives = self::questions($config['gives'] ?? null);

        return [
            'agent_id' => $agentId, 'prompt' => mb_substr($prompt, 0, 4000), 'credit_cap' => $cap > 0 ? $cap : null,
        ] + (empty($config['who']) ? [] : ['who' => self::who($config['who'], $label)])
            + ($gives === [] ? [] : ['gives' => $gives]);
    }

    /**
     * « Action » (08/12): one action of a connected application, its fields written with the {answers}, run as
     * the person who launches; whether to ask them first; the fields of its answer handed on.
     */
    private static function actionConfig(array $config, string $label): array
    {
        $app = mb_substr(trim((string) ($config['tool']['app'] ?? '')), 0, 80);
        $action = mb_substr(trim((string) ($config['tool']['action'] ?? '')), 0, 120);
        if ($app === '' || $action === '') {
            throw new ValidationException(__('Choose the application and its action for “:label”.', [':label' => $label]), 'nodes');
        }
        $arguments = [];
        foreach (array_slice((array) ($config['arguments'] ?? []), 0, 40, true) as $field => $value) {
            $field = mb_substr(trim((string) $field), 0, 80);
            if ($field !== '' && is_scalar($value)) {
                $arguments[$field] = mb_substr((string) $value, 0, 8000);
            }
        }
        $gives = [];
        foreach (array_slice((array) ($config['gives'] ?? []), 0, 12) as $one) {
            $name = mb_substr(trim((string) ($one['label'] ?? '')), 0, 60);
            if ($name !== '') {
                $gives[] = ['label' => $name, 'type' => 'text', 'path' => mb_substr(trim((string) ($one['path'] ?? $name)), 0, 120)];
            }
        }

        return ['tool' => ['app' => $app, 'action' => $action], 'arguments' => $arguments, 'approve' => !empty($config['approve'])]
            + ($gives === [] ? [] : ['gives' => $gives]);
    }

    private static function waitConfig(array $config, string $label): array
    {
        // Or an event of the folder (trou n°13, 26/10): the client's answer has its own block.
        $event = (string) ($config['event'] ?? '');
        if ($event !== '') {
            if (!in_array($event, self::WAIT_EVENTS, true)) {
                throw new ValidationException(__('Choose what “:label” waits for.', [':label' => $label]), 'nodes');
            }

            return ['event' => $event] + (!empty($config['who']) ? ['who' => self::who($config['who'], $label)] : []);
        }
        $days = max(0, min(365, (int) ($config['days'] ?? 0)));
        $hours = max(0, min(23, (int) ($config['hours'] ?? 0)));
        if ($days === 0 && $hours === 0) {
            throw new ValidationException(__('Say how long “:label” waits.', [':label' => $label]), 'nodes');
        }

        return ['days' => $days, 'hours' => $hours];
    }

    /** @return list<array{from: string, to: string, port: string}> */
    private static function edges(array $input, array $nodes): array
    {
        $edges = [];
        foreach ($input as $edge) {
            $edge = (array) $edge;
            $from = (string) ($edge['from'] ?? '');
            $target = (string) ($edge['to'] ?? '');
            if (!isset($nodes[$from], $nodes[$target]) || $from === $target) {
                throw new ValidationException(__('An arrow joins nothing.'), 'edges');
            }
            $ports = self::ports($nodes[$from]);
            $port = (string) ($edge['port'] ?? '');
            // The way taken when the block stops (verrou 6, 08/12): any working block, only when one is drawn.
            $fails = $port === self::FAILED && !in_array($nodes[$from]['type'], ['start', 'end', self::TODO], true);
            $port = $fails || count($ports) !== 1 ? $port : $ports[0];
            if (!$fails && !in_array($port, $ports, true)) {
                throw new ValidationException(__('An arrow leaving a yes / no block must say yes or no.'), 'edges');
            }
            $kept = ['from' => $from, 'to' => $target, 'port' => $port];
            if ($nodes[$from]['type'] === self::CHOICE && !$fails) {
                $kept['label'] = $nodes[$from]['config']['options'][(int) substr($port, 7)];
            }
            // A block not built yet keeps the names of its answers on its arrows.
            $label = mb_substr(trim((string) ($edge['label'] ?? '')), 0, 60);
            if ($nodes[$from]['type'] === self::TODO && $label !== '') {
                $kept['label'] = $label;
            }
            $edges[$from . '|' . $target . '|' . $port] = $kept;
        }

        return array_values($edges);
    }

    private static function assertShape(array $nodes, array $edges): void
    {
        $starts = array_keys(array_filter($nodes, static fn (array $node): bool => $node['type'] === 'start'));
        if (count($starts) !== 1) {
            throw new ValidationException(__('A process has exactly one start.'), 'nodes');
        }
        foreach ($edges as $edge) {
            if ($nodes[$edge['to']]['type'] === 'start' || $nodes[$edge['from']]['type'] === 'end') {
                throw new ValidationException(__('Nothing comes back to the start, nothing leaves an end.'), 'edges');
            }
        }
        $reached = self::reachable($starts[0], $edges);
        foreach ($nodes as $nodeId => $node) {
            if (!isset($reached[$nodeId])) {
                $message = __('“:label” is not joined to the start.', [':label' => $node['label']]);
                throw new ValidationException($message, 'edges');
            }
        }
        if (!in_array('end', array_column($nodes, 'type'), true)) {
            throw new ValidationException(__('A process needs an end.'), 'nodes');
        }
        self::assertRaces($nodes, $edges);
        self::assertBodies($nodes, $edges);
        self::assertLoopsThroughGates($nodes, $edges);
    }

    /** « The first to come » races at least two blocks; « at the same time » starts at least two. */
    private static function assertRaces(array $nodes, array $edges): void
    {
        foreach ($nodes as $nodeId => $node) {
            $leaving = array_filter(
                $edges,
                static fn (array $edge): bool => $edge['from'] === $nodeId && $edge['port'] === 'next',
            );
            if (in_array($node['type'], [self::RACE, self::TOGETHER], true) && count($leaving) < 2) {
                $message = __('Give “:label” at least two arrows: one for each thing it waits for.', [
                    ':label' => $node['label'] !== '' ? $node['label'] : ($node['type'] === self::RACE
                        ? __('The first to come')
                        : __('At the same time')),
                ]);
                throw new ValidationException($message, 'edges');
            }
        }
    }

    /**
     * What « For each » repeats (08/11): the blocks its « next » arrow leads to, closed on themselves. Nothing
     * else leads into them, they lead nowhere else, hold no End and no other « For each ».
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    private static function assertBodies(array $nodes, array $edges): void
    {
        foreach ($nodes as $nodeId => $node) {
            if ($node['type'] !== self::EACH) {
                continue;
            }
            $body = self::body($nodeId, $edges);
            if ($body === []) {
                $message = __('Give “:label” the blocks it repeats, on its first arrow.', [':label' => $node['label']]);
                throw new ValidationException($message, 'edges');
            }
            foreach ($body as $blockId) {
                if (in_array($nodes[$blockId]['type'], ['end', self::EACH], true)) {
                    $message = __('The blocks “:label” repeats hold no End and no other « For each ».', [
                        ':label' => $node['label'],
                    ]);
                    throw new ValidationException($message, 'nodes');
                }
            }
            foreach ($edges as $edge) {
                $inside = in_array($edge['to'], $body, true);
                $from = in_array($edge['from'], $body, true) || ($edge['from'] === $nodeId && $edge['port'] === 'next');
                if ($inside !== $from) {
                    $message = __(
                        'The blocks “:label” repeats lead only to one another; what follows goes on its « Then » arrow.',
                        [':label' => $node['label']],
                    );
                    throw new ValidationException($message, 'edges');
                }
            }
        }
    }

    /** @return list<string> the blocks a « For each » repeats: all its « next » arrow leads to */
    public static function body(string $nodeId, array $edges): array
    {
        $queue = [];
        foreach ($edges as $edge) {
            if ($edge['from'] === $nodeId && $edge['port'] === 'next') {
                $queue[] = $edge['to'];
            }
        }
        $body = [];
        while ($queue !== []) {
            $current = array_shift($queue);
            if ($current === $nodeId || in_array($current, $body, true)) {
                continue;
            }
            $body[] = $current;
            foreach ($edges as $edge) {
                if ($edge['from'] === $current) {
                    $queue[] = $edge['to'];
                }
            }
        }

        return $body;
    }

    /** @return array<string, true> in the order they are reached */
    private static function reachable(string $start, array $edges): array
    {
        $reached = [$start => true];
        $queue = [$start];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($edges as $edge) {
                if ($edge['from'] === $current && !isset($reached[$edge['to']])) {
                    $reached[$edge['to']] = true;
                    $queue[] = $edge['to'];
                }
            }
        }

        return $reached;
    }

    /** A loop that no yes / no block can leave would run for ever: refuse it. */
    private static function assertLoopsThroughGates(array $nodes, array $edges): void
    {
        $plain = array_filter(
            $edges,
            static fn (array $edge): bool => !in_array(
                $nodes[$edge['from']]['type'],
                [...self::GATES, self::TODO],
                true,
            ),
        );
        $incoming = array_fill_keys(array_keys($nodes), 0);
        foreach ($plain as $edge) {
            ++$incoming[$edge['to']];
        }
        $queue = array_keys(array_filter($incoming, static fn (int $count): bool => $count === 0));
        $seen = 0;
        while ($queue !== []) {
            $current = array_shift($queue);
            ++$seen;
            foreach ($plain as $edge) {
                if ($edge['from'] === $current && --$incoming[$edge['to']] === 0) {
                    $queue[] = $edge['to'];
                }
            }
        }
        if ($seen !== count($nodes)) {
            throw new ValidationException(__('A loop must go back through a yes / no block.'), 'edges');
        }
    }
}
