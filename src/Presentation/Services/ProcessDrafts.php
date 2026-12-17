<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\AgentAudience;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A process drawn from text (trou n°13, lot 4; tags 05/11). The drawing comes back unsaved: the editor
 * opens it for a person to read and save, with what Portia understood. Tags are applied as written
 * (ProcessTags); free sentences go to the AI. Positions, people and Agents are matched by name to the
 * workspace's own; a name that matches nothing becomes « whoever launches », and the notes say so.
 *
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 * @SuppressWarnings(PHPMD.NPathComplexity)
 */
class ProcessDrafts
{
    private const TYPES = [
        'task', 'agent', 'approval', 'client', 'notify', 'wait', 'end', 'todo', 'choice', 'designate', 'race',
        'together', 'if', 'each', 'meeting', 'document', 'folder', 'milestone', 'ask', 'share', 'action',
    ];
    private const WAIT_EVENTS = ['task.completed', 'meeting.transcribed', 'folder.document_added', 'folder.created'];

    /** @var list<array{level: string, text: string}> what shaping the drawing noticed */
    private array $notes = [];
    /** @var array<string, string> the roles the Designate steps give, plain name => name as written */
    private array $roles = [];

    public function __construct(
        private UtilityModelJson $generator,
        private AgentAudience $audience,
        private ?ProcessTemplates $templates = null,
    ) {
    }

    /** @param list<array{id: string, name: string}> $agents the Agents that may work alone */
    public function draw(WorkspaceEntity $workspace, string $description, array $agents, string $locale): array
    {
        $positions = $this->audience->settings($workspace)['positions'] ?? [];
        $people = self::people($workspace);
        if (!ProcessTags::has($description)) {
            $answer = $this->generator->json($workspace, self::prompt($description, $positions, $agents, $locale));

            return $this->shape($answer, $positions, $agents, $people) + ['source' => $description];
        }

        $read = ProcessTags::read($description);
        $notes = $read['notes'];
        $proses = array_values(array_filter(array_column($read['segments'], 'prose')));
        $translated = [];
        if ($proses !== []) {
            try {
                $prompt = self::prosePrompt($read['segments'], $positions, $agents, $locale);
                $translated = $this->generator->json($workspace, $prompt);
            } catch (Throwable $error) {
                error_log('process draft prose: ' . $error->getMessage());
                $notes[] = [
                    'level' => 'warn',
                    'text' => __('The AI could not read the free sentences: only the tags are drawn.'),
                ];
            }
        }
        $steps = self::spliced($read['segments'], (array) ($translated['chunks'] ?? []));
        $fromTags = count(array_filter(array_column($read['segments'], 'step')));
        $answer = [
            'name' => $read['name'] !== '' ? $read['name'] : (string) ($translated['name'] ?? ''),
            'description' => $read['description'] !== ''
                ? $read['description']
                : (string) ($translated['description'] ?? ''),
            'steps' => $steps,
            'launched_by' => $read['launched_by'],
            'then' => $read['then'],
            'ask' => $read['ask'],
            'starts' => $read['starts'],
            'working_days' => $read['working_days'],
            'phases' => $read['phases'],
        ];
        $processes = $this->templates?->all((string) $workspace->getId()) ?? [];
        $drawing = $this->shape($answer, $positions, $agents, $people, $processes);
        $summary = __(':tags blocks read from the tags, :ai drawn by the AI from the sentences.', [
            ':tags' => $fromTags, ':ai' => count($steps) - $fromTags,
        ]);
        $drawing['notes'] = [['level' => 'ok', 'text' => $summary], ...$notes, ...$drawing['notes']];

        return $drawing + ['source' => $description];
    }

    /** The AI's answer (or the tags read) as a drawing: known blocks, joined arrows, people matched, laid out. */
    public function shape(
        array $answer,
        array $positions,
        array $agents,
        array $people = [],
        array $processes = [],
    ): array {
        $this->notes = [];
        $this->roles = [];
        foreach ((array) ($answer['steps'] ?? []) as $step) {
            $becomes = trim(ltrim(trim((string) (((array) $step)['becomes'] ?? '')), '@'));
            if ((((array) $step)['type'] ?? '') === 'designate' && $becomes !== '') {
                $this->roles[ProcessTags::plain($becomes)] = $becomes;
            }
        }
        $nodes = [['id' => 'start', 'type' => 'start', 'label' => '', 'config' => []]];
        foreach (array_slice((array) ($answer['steps'] ?? []), 0, 59) as $index => $step) {
            $step = (array) $step;
            $type = (string) ($step['type'] ?? '');
            if (!in_array($type, self::TYPES, true)) {
                continue;
            }
            $label = mb_substr(trim((string) ($step['label'] ?? '')), 0, 120);
            $nodes[] = [
                'id' => 's' . $index, 'type' => $type, 'label' => $label,
                'config' => $this->config($type, $step, $label, $positions, $agents, $people),
                'key' => (string) (($step['id'] ?? '') !== '' ? $step['id'] : $index),
            ];
        }
        if (!in_array('end', array_column($nodes, 'type'), true)) {
            $nodes[] = ['id' => 'end', 'type' => 'end', 'label' => '', 'config' => [], 'key' => 'end'];
        }

        $edges = $this->edges($nodes, (array) ($answer['steps'] ?? []));

        return [
            'name' => mb_substr(trim((string) ($answer['name'] ?? '')), 0, 120),
            'description' => mb_substr(trim((string) ($answer['description'] ?? '')), 0, 500),
            'nodes' => self::laidOut($nodes, $edges),
            'edges' => $edges,
            'launched_by' => $this->launchers((array) ($answer['launched_by'] ?? []), $positions, $people),
            'then' => $this->next(trim((string) ($answer['then'] ?? '')), $processes),
            'ask' => ProcessTemplates::questions($answer['ask'] ?? null),
            'starts' => ProcessTemplates::starts($answer['starts'] ?? null),
            'working_days' => ($answer['working_days'] ?? false) === true,
            'phases' => array_map(fn (array $phase): array => isset($phase['late_who']) && is_string($phase['late_who'])
                ? ['late_who' => $this->who($phase['late_who'], $phase['name'], $positions, $people)] + $phase
                : $phase, (array) ($answer['phases'] ?? [])),
            'notes' => $this->notes,
        ];
    }

    /** « Launched by » (07/11): positions and members only; a name not found is left out, and said. */
    private function launchers(array $names, array $positions, array $people): array
    {
        $whos = [];
        foreach ($names as $name) {
            $positionId = self::named((string) $name, $positions);
            $personId = $positionId === null ? self::named((string) $name, $people) : null;
            if ($positionId === null && $personId === null) {
                $this->notes[] = ['level' => 'warn', 'text' => __(
                    '“:name” is not a position or a person of the workspace: left out of who launches.',
                    [':name' => $name],
                )];
                continue;
            }
            $whos[] = $positionId !== null
                ? ['type' => 'position', 'id' => $positionId]
                : ['type' => 'user', 'id' => $personId];
        }

        return $whos;
    }

    /** « Then » (07/11): the process of that name, or nothing, said. */
    private function next(string $name, array $processes): string
    {
        if ($name === '') {
            return '';
        }
        $found = self::named(trim($name, " «»\"“”"), $processes);
        if ($found === null) {
            $this->notes[] = ['level' => 'warn', 'text' => __(
                'No process is called “:name”: nothing starts at the end.',
                [':name' => $name],
            )];
        }

        return $found ?? '';
    }

    private function config(
        string $type,
        array $step,
        string $label,
        array $positions,
        array $agents,
        array $people,
    ): array {
        $kept = array_filter([
            'phase' => mb_substr(trim((string) ($step['phase'] ?? '')), 0, 60),
        ], static fn (string $value): bool => $value !== '');

        return $this->block($type, $step, $label, $positions, $agents, $people)
            + $this->followUps($type, $step, $label, $positions, $people) + $kept;
    }

    /** Reminder, lateness, people forbidden (06/11): only the ones written. */
    private function followUps(string $type, array $step, string $label, array $positions, array $people): array
    {
        $who = fn (mixed $name): array => $this->who((string) $name, $label, $positions, $people);
        $kept = [];
        if (!empty($step['remind_plan'])) {
            $kept['remind_plan'] = array_values(array_map('intval', (array) $step['remind_plan']));
            if (($step['remind_who'] ?? '') !== '') {
                $kept['remind_who'] = $who($step['remind_who']);
            }
        } elseif ((int) ($step['remind_days'] ?? 0) > 0) {
            $kept['remind_days'] = min(30, (int) $step['remind_days']);
            if (($step['remind_who'] ?? '') !== '') {
                $kept['remind_who'] = $who($step['remind_who']);
            }
        }
        $late = (string) ($step['late_who'] ?? '');
        if ($late !== '' && (int) ($step['due_days'] ?? 0) > 0) {
            $kept['late_who'] = $who($late);
        }
        if ($late !== '' && (int) ($step['due_days'] ?? 0) === 0) {
            $this->notes[] = ['level' => 'warn', 'text' => __(
                '“:label” has no due date: « if late » is left out.',
                [':label' => $label],
            )];
        }
        if (in_array($step['when'] ?? '', self::WAIT_EVENTS, true)) {
            $kept['when'] = $step['when'];
        }
        // « consigne : » or « message : » (essai 16/12): what the person does here,
        // on every block a person handles.
        $said = trim((string) ($step['message'] ?? $step['instruction'] ?? ''));
        if ($said !== '' && in_array($type, ProcessTemplates::BRIEFED, true)) {
            $kept['message'] = mb_substr($said, 0, 4000);
        }
        foreach (['optional', 'on_demand'] as $flag) {
            if (!empty($step[$flag])) {
                $kept[$flag] = true;
            }
        }
        if (!empty($step['forbidden'])) {
            $kept['forbidden'] = array_map($who, array_slice((array) $step['forbidden'], 0, 12));
        }
        if (in_array($step['assign'] ?? null, ProcessTemplates::ASSIGN_MODES, true)) {
            $kept['assign'] = $step['assign'];
        }
        if (in_array($type, ['notify', 'task', 'choice', 'designate', 'meeting', 'document', 'present'], true) && !empty($step['others'])) {
            $kept['others'] = array_map($who, array_slice((array) $step['others'], 0, 11));
        }

        return $kept;
    }

    private function block(
        string $type,
        array $step,
        string $label,
        array $positions,
        array $agents,
        array $people,
    ): array {
        $named = (string) ($step['who'] ?? $step['position'] ?? '');

        return match ($type) {
            'task', 'meeting', 'document', 'present' => [
                'who' => $this->who($named, $label, $positions, $people),
                'due_days' => max(0, min(365, (int) ($step['due_days'] ?? 0))),
                'template' => (string) ($step['template'] ?? ''),
            ] + (isset($step['meet']) ? ['meet' => $step['meet']] : []),
            // By one person, or by several in turn, all, or the first to answer (06/11).
            'approval' => [
                'who' => $this->who($named, $label, $positions, $people),
                'due_days' => max(0, min(365, (int) ($step['due_days'] ?? 0))),
                'mode' => in_array($step['mode'] ?? null, ProcessTemplates::APPROVAL_MODES, true)
                    ? $step['mode']
                    : 'one',
                'others' => array_map(
                    fn (mixed $name): array => $this->who((string) $name, $label, $positions, $people),
                    array_slice((array) ($step['others'] ?? []), 0, 11),
                ),
            ],
            'notify' => [
                'who' => $this->who($named, $label, $positions, $people),
                'message' => mb_substr(trim((string) ($step['message'] ?? '')), 0, 1000),
            ],
            'choice' => [
                'who' => $this->who($named, $label, $positions, $people),
                'due_days' => max(0, min(365, (int) ($step['due_days'] ?? 0))),
                'options' => array_slice(array_values(array_unique(array_map(
                    static fn (array $branch): string => mb_substr(trim((string) $branch[0]), 0, 60),
                    (array) ($step['branches'] ?? []),
                ))), 0, 8),
            ],
            'designate' => [
                'who' => $this->who($named, $label, $positions, $people),
                'due_days' => max(0, min(365, (int) ($step['due_days'] ?? 0))),
                'among' => array_map(
                    fn (mixed $name): array => $this->who((string) $name, $label, $positions, $people),
                    array_slice((array) ($step['among'] ?? []), 0, 12),
                ),
                'becomes' => mb_substr(trim(ltrim(trim((string) ($step['becomes'] ?? '')), '@')), 0, 60),
            ],
            // « Share out » (11/11): among whom the person may hand tasks; nobody named, anyone on the folder.
            'share' => [
                'who' => $this->who($named, $label, $positions, $people),
                'due_days' => max(0, min(365, (int) ($step['due_days'] ?? 0))),
                'among' => array_map(
                    fn (mixed $name): array => $this->who((string) $name, $label, $positions, $people),
                    array_slice((array) ($step['among'] ?? []), 0, 12),
                ),
            ],
            'agent' => $this->agent($step, $label, $agents, $named, $positions, $people),
            // A direct action (08/12): checked against the person's applications when the sheet is read.
            'action' => [
                'tool' => (array) ($step['tool'] ?? []), 'arguments' => (array) ($step['with'] ?? []),
                'approve' => !empty($step['approve']), 'gives' => (array) ($step['gives'] ?? []),
            ],
            'ask' => [
                'who' => $this->who($named, $label, $positions, $people),
                'due_days' => max(0, min(365, (int) ($step['due_days'] ?? 0))),
                'questions' => (array) ($step['questions'] ?? []),
            ],
            'folder' => [
                'name' => mb_substr(trim((string) ($step['name'] ?? '')), 0, 120),
                'subfolders' => array_slice(array_map('strval', (array) ($step['subfolders'] ?? [])), 0, 12),
                'team' => (string) ($step['team'] ?? ''),
            ],
            // Whose answer is awaited (19/11), how long, and the way on without it (08/11).
            'client' => [
                'from' => mb_substr(trim((string) ($step['from'] ?? '')), 0, 60),
                'due_days' => max(0, min(365, (int) ($step['due_days'] ?? 0))),
                'silent' => (string) ($step['silent'] ?? ''),
            ],
            'if' => (array) ($step['condition'] ?? []),
            'each' => [
                'list' => (string) ($step['list'] ?? ''), 'mode' => (string) ($step['mode'] ?? 'together'),
                'enough' => (int) ($step['enough'] ?? 0),
            ],
            // Or an event of the folder, as the editor offers (27/10).
            'wait' => in_array($step['event'] ?? '', self::WAIT_EVENTS, true)
                ? ['event' => $step['event']]
                : self::waitTime($step),
            'todo' => [
                'title' => mb_substr((string) ($step['title'] ?? $label), 0, 60),
                'tag' => mb_substr((string) ($step['tag'] ?? ''), 0, 2000),
                'why' => mb_substr((string) ($step['why'] ?? ''), 0, 300),
            ],
            default => [],
        };
    }

    private static function waitTime(array $step): array
    {
        $days = max(0, min(365, (int) ($step['days'] ?? 1)));
        $hours = max(0, min(23, (int) ($step['hours'] ?? 0)));

        return $days === 0 && $hours === 0 ? ['days' => 1, 'hours' => 0] : ['days' => $days, 'hours' => $hours];
    }

    private function agent(array $step, string $label, array $agents, string $named = '', array $positions = [], array $people = []): array
    {
        $name = trim((string) ($step['agent'] ?? ''));
        $agentId = self::named($name, $agents);
        if ($agentId === null) {
            $agentId = $agents[0]['id'] ?? '';
            if ($name !== '' || $agentId === '') {
                $this->notes[] = ['level' => 'warn', 'text' => $agentId === ''
                    ? __('No Agent may work on its own yet for “:label”: choose one before saving.', [
                        ':label' => $label,
                    ])
                    : __(
                        '“:name” is not an Agent that may work on its own: '
                            . '“:label” got the first one, change it if needed.',
                        [':name' => $name, ':label' => $label],
                    )];
            }
        }
        $cap = (float) ($step['credit_cap'] ?? 0);

        return [
            'agent_id' => $agentId,
            'prompt' => mb_substr(trim((string) ($step['instruction'] ?? '')), 0, 4000),
            'credit_cap' => $cap > 0 ? $cap : null,
        ] + ($named === '' ? [] : ['who' => $this->who($named, $label, $positions, $people)])
            + (empty($step['gives']) ? [] : ['gives' => (array) $step['gives']]);
    }

    private function who(string $name, string $label, array $positions, array $people): array
    {
        $name = trim(ltrim(trim($name), '@'));
        if ($name === '' || $name === 'launcher') {
            return ['type' => 'launcher', 'id' => null];
        }
        // The person a Designate step of this process will name (05/11).
        if (isset($this->roles[ProcessTags::plain($name)])) {
            return ['type' => 'role', 'id' => $this->roles[ProcessTags::plain($name)]];
        }
        $positionId = self::named($name, $positions);
        if ($positionId !== null) {
            return ['type' => 'position', 'id' => $positionId];
        }
        $personId = self::named($name, $people);
        if ($personId !== null) {
            return ['type' => 'user', 'id' => $personId];
        }
        $this->notes[] = ['level' => 'warn', 'text' => __(
            '“:name” is not a position or a person of the workspace: “:label” goes to whoever launches.',
            [':name' => $name, ':label' => $label],
        )];

        return ['type' => 'launcher', 'id' => null];
    }

    private static function named(string $name, array $list): ?string
    {
        $wanted = ProcessTags::plain($name);
        foreach ($list as $item) {
            if ($wanted !== '' && ProcessTags::plain((string) $item['name']) === $wanted) {
                return (string) $item['id'];
            }
        }

        return null;
    }

    /**
     * Each step leads to the next one unless it names where it goes; a yes / no step names
     * both (« yes » and « no »), the « no » usually going back to an earlier step. A block not
     * built yet keeps its named answers as labelled arrows.
     *
     * @SuppressWarnings(PHPMD.ExcessiveMethodLength)
     */
    private function edges(array $nodes, array $steps): array
    {
        $byKey = array_column($nodes, 'id', 'key');
        $edges = [['from' => 'start', 'to' => $nodes[1]['id'] ?? 'end', 'port' => 'next']];
        $count = count($nodes);
        $target = function (string $named, ?string $otherwise, string $label) use ($byKey): ?string {
            if ($named !== '' && !isset($byKey[$named])) {
                $this->notes[] = ['level' => 'warn', 'text' => __(
                    '“#:ref” is not a mark of this text: “:label” goes on to the next block.',
                    [':ref' => $named, ':label' => $label],
                )];
            }

            return $byKey[$named] ?? $otherwise;
        };
        $stepOf = static fn (array $node): array => (array) ($steps[(int) substr($node['id'], 1)] ?? []);
        // The blocks of a « first to come » go on, by default, to the block after the last of them (06/11).
        $afterRace = [];
        $together = [];
        for ($index = 1; $index < $count; ++$index) {
            if ($nodes[$index]['type'] === 'together') {
                $together[] = (string) ($stepOf($nodes[$index])['id'] ?? '');
            }
            $group = (string) ($stepOf($nodes[$index])['in_race'] ?? $stepOf($nodes[$index])['in_each'] ?? '');
            if ($group !== '') {
                $afterRace[$group] = $nodes[$index + 1]['id'] ?? null;
            }
        }
        for ($index = 1; $index < $count; ++$index) {
            $node = $nodes[$index];
            if ($node['type'] === 'end') {
                continue;
            }
            $step = $stepOf($node);
            $following = array_key_exists((string) ($step['in_race'] ?? ''), $afterRace)
                ? $afterRace[$step['in_race']]
                : ($nodes[$index + 1]['id'] ?? null);
            // The blocks of « at the same time » end where they are: it goes on once they are all over (07/11).
            if (in_array((string) ($step['in_race'] ?? ''), $together, true)) {
                $following = null;
            }
            // The blocks of « for each » follow one another, and the last ends there (08/11).
            $each = (string) ($step['in_each'] ?? '');
            if ($each !== '') {
                $following = ($nodes[$index + 1]['id'] ?? null) === ($afterRace[$each] ?? null)
                    ? null
                    : ($nodes[$index + 1]['id'] ?? null);
            }
            if ($node['type'] === 'each') {
                $first = $byKey[(string) (($step['body'] ?? [])[0] ?? '')] ?? null;
                if ($first !== null) {
                    $edges[] = ['from' => $node['id'], 'to' => $first, 'port' => 'next'];
                }
                $after = $target((string) ($step['then'] ?? ''), $afterRace[(string) $step['id']] ?? null, $node['label']);
                if ($after !== null) {
                    $edges[] = ['from' => $node['id'], 'to' => $after, 'port' => 'after'];
                }
                continue;
            }
            if (in_array($node['type'], ['race', 'together'], true)) {
                foreach ((array) ($step['rivals'] ?? []) as $rival) {
                    $goal = $byKey[(string) $rival] ?? null;
                    if ($goal !== null) {
                        $edges[] = ['from' => $node['id'], 'to' => $goal, 'port' => 'next'];
                    }
                }
                $after = $node['type'] === 'together'
                    ? $target((string) ($step['then'] ?? ''), $afterRace[(string) $step['id']] ?? null, $node['label'])
                    : null;
                if ($after !== null) {
                    $edges[] = ['from' => $node['id'], 'to' => $after, 'port' => 'after'];
                }
                continue;
            }
            if (in_array($node['type'], ['todo', 'choice'], true) && !empty($step['branches'])) {
                $options = $node['config']['options'] ?? [];
                foreach ($step['branches'] as [$answer, $ref]) {
                    $goal = $target((string) $ref, $following, $node['label']);
                    $answer = mb_substr(trim((string) $answer), 0, 60);
                    $port = $node['type'] === 'choice' ? 'option-' . array_search($answer, $options, true) : 'next';
                    if ($goal !== null && $goal !== $node['id']) {
                        $edges[] = ['from' => $node['id'], 'to' => $goal, 'port' => $port, 'label' => $answer];
                    }
                }
                continue;
            }
            $gate = in_array($node['type'], [...ProcessTemplates::GATES, ProcessTemplates::IF], true);
            foreach ($gate ? ['yes', 'no'] : ['next'] as $port) {
                $named = (string) ($step[$port === 'next' ? 'then' : $port] ?? '');
                // An « If » goes on to the next block by the answer it was not given an arrow for.
                $onward = $port === 'no' && $node['type'] !== ProcessTemplates::IF ? null : $following;
                $goal = $target($named, $onward, $node['label']);
                if ($goal !== null && $goal !== $node['id']) {
                    $edges[] = ['from' => $node['id'], 'to' => $goal, 'port' => $port];
                }
            }
            // The way a block takes when it cannot go on (verrou 6, 08/12), only when one is written.
            if (($step['failed'] ?? '') !== '' && !in_array($node['type'], ['start', 'end', ProcessTemplates::TODO], true)) {
                $goal = $target((string) $step['failed'], null, $node['label']);
                if ($goal !== null && $goal !== $node['id']) {
                    $edges[] = ['from' => $node['id'], 'to' => $goal, 'port' => ProcessTemplates::FAILED];
                }
            }
            // The client's third answer (11/11): a refusal goes its own way, only when one is written.
            if ($node['type'] === 'client' && ($step['refused'] ?? '') !== '') {
                $goal = $target((string) $step['refused'], null, $node['label']);
                if ($goal !== null && $goal !== $node['id']) {
                    $edges[] = ['from' => $node['id'], 'to' => $goal, 'port' => 'refused'];
                }
            }
        }

        return $edges;
    }

    /** Blocks per line: a long process wraps instead of shrinking to fit a narrow canvas. */
    private const PER_LINE = 4;

    /**
     * Left to right by distance from the start; a branch sits under the main line. Every PER_LINE
     * columns the process goes on under the previous line, like text.
     */
    private static function laidOut(array $nodes, array $edges): array
    {
        $depth = ['start' => 0];
        $queue = ['start'];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($edges as $edge) {
                if ($edge['from'] === $current && !isset($depth[$edge['to']])) {
                    $depth[$edge['to']] = $depth[$current] + 1;
                    $queue[] = $edge['to'];
                }
            }
        }
        $rows = [];
        $places = [];
        foreach ($nodes as $index => $node) {
            $column = $depth[$node['id']] ?? count($depth);
            $rows[$column] = ($rows[$column] ?? -1) + 1;
            $places[$index] = [$column, $rows[$column]];
        }
        $lineHeight = (max([0, ...$rows]) + 2) * 150;
        foreach ($nodes as $index => &$node) {
            [$column, $row] = $places[$index];
            $line = intdiv($column, self::PER_LINE);
            $node += ['x' => ($column % self::PER_LINE) * 300, 'y' => $line * $lineHeight + $row * 150];
            unset($node['key']);
        }

        return $nodes;
    }

    /**
     * The steps in the order of the text: the tags' as read, each sentence's as the AI drew them. The
     * AI's ids are prefixed so they never take a tag's mark; its arrows to a tag's mark are kept.
     */
    private static function spliced(array $segments, array $chunks): array
    {
        // The AI may draw a tagged step again (seen on the recette, 05/11): a tag is never doubled.
        $fixed = array_column(array_filter(array_column($segments, 'step')), 'label');
        $fixed = array_map(ProcessTags::plain(...), $fixed);
        $hasEnd = in_array('end', array_column(array_filter(array_column($segments, 'step')), 'type'), true);
        $steps = [];
        $chunk = 0;
        foreach ($segments as $segment) {
            if (isset($segment['step'])) {
                $steps[] = $segment['step'];
                continue;
            }
            $drawn = array_values(array_filter(
                (array) ($chunks[$chunk] ?? []),
                static fn (mixed $step): bool => is_array($step)
                    && !in_array(ProcessTags::plain((string) ($step['label'] ?? '')), $fixed, true)
                    && ($step['type'] ?? '') !== 'todo'
                    && !($hasEnd && ($step['type'] ?? '') === 'end'),
            ));
            $own = array_filter(array_map(static fn (array $step): string => (string) ($step['id'] ?? ''), $drawn));
            $rename = static fn (mixed $ref): string => in_array((string) $ref, $own, true)
                ? 'p' . $chunk . '-' . $ref
                : (string) $ref;
            foreach ($drawn as $step) {
                foreach (['id', 'then', 'yes', 'no', 'refused', 'failed'] as $key) {
                    if (isset($step[$key])) {
                        $step[$key] = $rename($step[$key]);
                    }
                }
                $steps[] = $step;
            }
            ++$chunk;
        }

        return $steps;
    }

    private static function people(WorkspaceEntity $workspace): array
    {
        $people = [];
        foreach ([$workspace->getOwner(), ...$workspace->getUsers()] as $person) {
            $people[] = [
                'id' => (string) $person->getId(),
                'name' => trim($person->getFirstName()->value . ' ' . $person->getLastName()->value),
            ];
        }

        return $people;
    }

    private static function names(array $list): string
    {
        return $list === []
            ? '(none)'
            : implode(', ', array_map(static fn (array $item): string => (string) $item['name'], $list));
    }

    private static function types(): string
    {
        return <<<TYPES
            - "task": a person does something. Add "position" (one of the positions below, or "") and "due_days".
            - "agent": an AI Agent works on the folder. Add "agent" (one of the Agents below) and "instruction".
            - "approval": a person approves or refuses. Add "position", "yes" and "no" (ids of the steps to go to).
              When several people approve, add "others" (more positions) and "mode": "chain" (one after the
              other), "all" (everyone must approve) or "first" (the first answer decides).
            - "client": wait for an answer from someone the person names (a client, an insurer, a supplier…), noted by hand in the folder; "from" says whose, as the person said it ("l'assureur"). Add "yes" and "no". If a delay is said, add "due_days", and "silent": "yes" or "no", the way on when no answer came by then.
            - "choice": a person picks one of several named answers. Add "position" and "branches":
              [["answer", "id of the step to go to"], ...], at least two.
            - "designate": a person picks who does what follows. Add "position" (who picks), "among" (a list of
              positions or people to pick from) and "becomes" (a role name; later steps may use it as "position").
            - "meeting": a person holds a meeting; it goes on once its transcript is in the folder. Add "position".
            - "document": a person puts a document in the folder; it goes on once it is there. Add "position".
            - "folder": acts on the folder. Add "name" (a folder to open for this run, e.g. "{Client name}", or ""), "subfolders" (names to create) and "team" (a team to put it in, or "").
            - "ask": a person answers "questions" on the way (list of {"label","type":"text"|"yesno"}); later blocks use them like those of the start. Add "position".
            - "milestone": a marker such as « Interviews over »; nothing to do.
            A working block may add "when": one of the events above, to open only once it comes in the folder.
            A working block may add "optional": true (it can be skipped) or "on_demand": true (only if asked for).
            - "notify": tell a person. Add "position" and "message".
            - "wait": wait some days (add "days"), or an event of the folder (add "event": "task.completed",
              "meeting.transcribed", "folder.document_added" or "folder.created").
            - "end": the process ends.
            TYPES;
    }

    private static function prompt(string $description, array $positions, array $agents, string $locale): string
    {
        $positionNames = self::names($positions);
        $agentNames = self::names($agents);
        $types = self::types();

        return <<<PROMPT
            You draw a work process for an agency, as JSON only, no prose.
            Write every label, message and instruction in this language: {$locale}.

            The process to draw: {$description}

            Return {"name": "...", "description": "one sentence", "steps": [...]}, the steps in order.
            Each step: {"id": "short-id", "type": "...", "label": "a few words", ...}.
            Types:
            {$types}
            A step goes on to the next one, unless it says "then": "id". A refusal ("no") usually goes back
            to the step that must be redone. Keep it short: 4 to 12 steps.

            Positions of the workspace: {$positionNames}
            Agents that may work alone: {$agentNames}
            PROMPT;
    }

    /** The free sentences only: the tagged steps are fixed, shown for context and as targets of arrows. */
    private static function prosePrompt(array $segments, array $positions, array $agents, string $locale): string
    {
        $lines = [];
        $chunk = 0;
        foreach ($segments as $segment) {
            if (isset($segment['step'])) {
                $step = $segment['step'];
                $lines[] = 'FIXED STEP ' . json_encode(
                    ['id' => $step['id'] ?: null, 'type' => $step['type'], 'label' => $step['label']],
                    JSON_UNESCAPED_UNICODE,
                );
                continue;
            }
            $lines[] = 'SENTENCES #' . $chunk++ . ': ' . $segment['prose'];
        }
        $text = implode("\n", $lines);
        $positionNames = self::names($positions);
        $agentNames = self::names($agents);
        $types = self::types();

        return <<<PROMPT
            A person writes a work process as text. Some steps are already fixed; never change, repeat or
            remove them, and never draw a step that a FIXED STEP already does. Turn only each group of
            SENTENCES into the steps it describes, as JSON only, no prose.
            Write every label, message and instruction in this language: {$locale}.

            {$text}

            Return {"name": "...", "description": "one sentence", "chunks": [[...], [...]]}: one list of steps
            per group of SENTENCES, in order ({$chunk} lists). A group that only gives context, or repeats a
            fixed step, gets an empty list. Each step: {"id": "short-id", "type": "...", "label": "a few words", ...}.
            Types:
            {$types}
            A step goes on to the next one in the text, unless it says "then": "id"; an id may be a fixed
            step's id.

            Positions of the workspace: {$positionNames}
            Agents that may work alone: {$agentNames}
            PROMPT;
    }
}
