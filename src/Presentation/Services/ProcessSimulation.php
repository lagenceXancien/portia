<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\AgentDefinitions;
use Presentation\Validation\ValidationException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Tries a whole process before it exists (lots D1 and D2, 28/12), without anything happening and at no cost: each case
 * follows one path to its end on the real engine, in a copy that touches nothing (ProcessSandbox), with invented or
 * given answers. Nothing is kept: the result is read by whoever asked for it, once.
 *
 * Not to be taken for ProcessDryRun, where the Agents of a published process really work, and are paid for.
 */
final class ProcessSimulation
{
    public const DONE = 'done';
    /** A step stopped the process, and says why. */
    public const BLOCKED = 'blocked';
    /** Nothing answers a step, and nothing says what to do then. */
    public const WAITING = 'waiting';
    /** Cut before its end: too many steps, or an unforeseen trouble. */
    public const INTERRUPTED = 'interrupted';
    /** The case the person makes by changing how steps end. */
    public const CHOSEN = 'chosen';

    private const MAX_MOVES = 150;
    private const MAX_TEXT = 300;
    private const MAX_PROMPT = 2000;

    public function __construct(
        private AgentDefinitions $agents,
        private ProcessActions $actions,
        private DocumentTemplates $models,
        private ProcessTemplates $templates,
    ) {
    }

    /**
     * @param array<string,mixed> $process as drawn, published or not
     * @param array<string,string|list<string>> $values what each name is given, instead of an example
     * @param array<string,string|list<string>> $ends how steps end, by block: one more case, played first
     * @param string $from the case these ends were changed in: all the rest goes as it did there
     * @return array<string,mixed>
     */
    public function simulate(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $process,
        array $values = [],
        array $ends = [],
        string $from = ProcessTrialCase::SUCCESS,
    ): array {
        $process = ProcessTemplates::publishable($process);
        $given = [];
        foreach ($values as $name => $value) {
            $given[ProcessTags::key((string) $name)] = $value;
        }
        $fields = $this->fields($process, $workspace, $user);
        $cases = [];
        $followed = [];
        foreach (ProcessTrialCase::ALL as $name) {
            $played = $this->play(
                $workspace,
                $user,
                $process,
                new ProcessTrialCase($name, $process, $given, [], $fields),
            );
            $followed += $played['followed'];
            // A case that changes nothing to this process says nothing about it.
            $cases[(string) json_encode([$played['state'], $played['steps']])] ??= ['name' => $name] + $played;
        }
        if ($ends !== []) {
            $base = in_array($from, ProcessTrialCase::ALL, true) ? $from : ProcessTrialCase::SUCCESS;
            $case = new ProcessTrialCase($base, $process, $given, $ends, $fields);
            $played = $this->play($workspace, $user, $process, $case);
            $followed += $played['followed'];
            array_unshift($cases, ['name' => self::CHOSEN] + $played);
        }

        return [
            'cases' => array_map(
                static fn (array $case): array => array_diff_key($case, ['followed' => 1]),
                array_values($cases),
            ),
            'data' => $this->data(
                $process,
                new ProcessTrialCase(ProcessTrialCase::SUCCESS, $process, $given, [], $fields),
            ),
            'ways' => $this->ways($process, $followed),
            'then' => $this->after($process, (string) $workspace->getId()),
        ];
    }

    /** @return array<string,mixed> the case played to its end, on a clock of its own */
    private function play(WorkspaceEntity $workspace, UserEntity $user, array $process, ProcessTrialCase $case): array
    {
        return ProcessClock::trial(fn (): array => $this->played($workspace, $user, $process, $case));
    }

    /** @return array<string,mixed> */
    private function played(WorkspaceEntity $workspace, UserEntity $user, array $process, ProcessTrialCase $case): array
    {
        $sandbox = new ProcessSandbox($workspace, $user, $case, $this->agents, $this->actions, $this->models);
        $answers = [];
        foreach ((array) ($process['ask'] ?? []) as $question) {
            $answers[$question['label']] = $case->value($question, 1);
        }
        $trace = ['steps' => [], 'followed' => [], 'passages' => [], 'read' => 0];
        $state = self::INTERRUPTED;
        $why = '';
        try {
            $run = $sandbox->launch($process, $answers);
            for ($move = 0; $move < self::MAX_MOVES; ++$move) {
                $run = $sandbox->run($run['id']);
                $trace = $this->traced($trace, $run, $sandbox, $case);
                if ($run['status'] !== 'active') {
                    $state = $run['status'] === 'done' ? self::DONE : self::BLOCKED;
                    break;
                }
                if (!$this->move($sandbox, $case, $run)) {
                    $state = self::WAITING;
                    break;
                }
            }
        } catch (ValidationException $error) {
            // An answer is missing: the trial stops there and says which, it never makes one up.
            [$state, $why] = [self::WAITING, $error->getMessage()];
        } catch (Throwable $error) {
            error_log('process simulation: ' . $error->getMessage());
            $why = __('The trial could not go further.');
        }
        if ($state !== self::DONE && isset($run)) {
            $trace = $this->stillOpen($trace, $run, $sandbox, $case);
        }
        $last = end($trace['steps']) ?: [];
        if (($last['reason'] ?? '') === 'loop_limit') {
            $state = self::INTERRUPTED;
        }

        return ['state' => $state, 'why' => $why, 'steps' => $trace['steps'], 'followed' => $trace['followed']];
    }

    /** One step waited for ends, or the time goes to the next deadline; false when nothing can happen any more. */
    private function move(ProcessSandbox $sandbox, ProcessTrialCase $case, array $run): bool
    {
        foreach ($run['payload']['steps'] as $nodeId => $step) {
            if ($step['status'] === 'active' && $this->answered($sandbox, $case, $run, (string) $nodeId)) {
                return true;
            }
        }
        $deadlines = [];
        foreach ($run['payload']['steps'] as $nodeId => $step) {
            $config = (array) ($run['payload']['nodes'][$nodeId]['config'] ?? []);
            if ($step['status'] !== 'active') {
                continue;
            }
            if (isset($step['until'])) {
                $deadlines[] = (int) $step['until'];
            } elseif (!empty($config['silent']) && (int) ($config['due_days'] ?? 0) > 0) {
                $isWorking = ProcessSteps::countsWorkingDays($run);
                $deadlines[] = ProcessSteps::dueAt((int) $step['started_at'], (int) $config['due_days'], $isWorking);
            }
        }
        if ($deadlines === []) {
            return false;
        }
        ProcessClock::goTo(min($deadlines));
        $sandbox->runs->advance($run);

        return true;
    }

    /** Ends this step as the case says, by the gesture a person would make; false when it waits for something else. */
    private function answered(ProcessSandbox $sandbox, ProcessTrialCase $case, array $run, string $nodeId): bool
    {
        $node = $run['payload']['nodes'][$nodeId];
        $step = $run['payload']['steps'][$nodeId];
        $end = $case->end($node, (int) $step['count']);
        if ($end === ProcessTrialCase::NOBODY) {
            return false;
        }
        $runs = $sandbox->runs;
        $event = $this->awaited($node, $step, $end);
        if ($event !== null) {
            $sandbox->event($run, $event);
            $runs->advance($run);

            return true;
        }
        $task = $this->openTask($sandbox, $step);
        if ($task === null) {
            return false;
        }
        $person = $task->getAssignees()[0] ?? $sandbox->people[$run['payload']['launcher_id']];
        $candidate = (string) ($step['candidates'][0]['id'] ?? '');
        match ($node['type']) {
            'approval', 'action' => $runs->decide($run, $nodeId, $person, $end !== 'no', ''),
            'client' => $runs->clientAnswered($run, $nodeId, $person, $end, ''),
            'choice' => $runs->choose($run, $nodeId, $person, (int) substr($end, strlen('option-')), ''),
            'designate' => $runs->designate($run, $nodeId, $person, $candidate, ''),
            'present' => $runs->presentedLive($run, $nodeId, $person, date('Y-m-d', ProcessClock::now()), ''),
            'share' => $runs->share($run, $nodeId, $person, [['title' => __('Trial task'), 'person' => $candidate]]),
            'ask' => $runs->fill($run, $nodeId, $person, $this->answers($case, $node, (int) $step['count'])),
            'document' => $this->closed($sandbox, $run, $task),
            default => $runs->complete($run, $nodeId, $person),
        };

        return true;
    }

    /** The event this step waits for before it goes on, if any. */
    private function awaited(array $node, array $step, string $end): ?string
    {
        if (isset($node['config']['when']) && !isset($step['opened'])) {
            return (string) $node['config']['when'];
        }
        if ($node['type'] === 'document' && !isset($step['document_id']) && $end !== ProcessTrialCase::MISSING) {
            return ProcessTemplates::HELD['document'];
        }

        return $node['type'] === 'wait' && isset($node['config']['event']) ? (string) $node['config']['event'] : null;
    }

    /** A document step ticked by hand: made from a model it is there, otherwise it never came. */
    private function closed(ProcessSandbox $sandbox, array $run, WorkFolderTaskEntity $task): array
    {
        $task->setStatus(WorkFolderTaskStatus::DONE);

        return $sandbox->runs->advance($run);
    }

    private function openTask(ProcessSandbox $sandbox, array $step): ?WorkFolderTaskEntity
    {
        foreach ((array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null])) as $taskId) {
            $task = $sandbox->tasks->ofId(new Id((string) $taskId));
            if (!in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                return $task;
            }
        }

        return null;
    }

    /** @return array<string,string> */
    private function answers(ProcessTrialCase $case, array $node, int $count): array
    {
        $answers = [];
        foreach ((array) $node['config']['questions'] as $question) {
            $answers[$question['label']] = $case->value($question, $case->turn((string) $node['id'], $count));
        }

        return $answers;
    }

    /**
     * What the engine noted since the last look, a line for each passage of a step.
     *
     * @param array<string,mixed> $trace « steps », « followed » by way, « passages » by block, how much was « read »
     * @return array<string,mixed> the same, further on
     */
    private function traced(array $trace, array $run, ProcessSandbox $sandbox, ProcessTrialCase $case): array
    {
        $payload = $run['payload'];
        foreach (array_slice($payload['history'], $trace['read']) as $entry) {
            ++$trace['read'];
            $nodeId = (string) $entry['node'];
            $trace['passages'][$nodeId] = ($trace['passages'][$nodeId] ?? 0) + 1;
            $trace['followed'][ProcessTrialCase::drawn($nodeId) . ' ' . $entry['port']] = true;
            if ($payload['nodes'][$nodeId]['type'] !== 'start') {
                $trace['steps'][] = $this->line(
                    $run,
                    $nodeId,
                    $trace['passages'][$nodeId],
                    (string) $entry['port'],
                    (int) $entry['at'],
                    $sandbox,
                    $case,
                );
            }
        }
        // The branches of « at the same time » and the items of « for each » start before the block itself ends.
        foreach (array_keys($payload['steps']) as $nodeId) {
            $trace['followed'][ProcessTrialCase::drawn((string) $nodeId) . ' ' . $this->opens(
                $payload['nodes'][$nodeId],
            )] = true;
        }

        return $trace;
    }

    private function opens(array $node): string
    {
        return in_array($node['type'], [ProcessTemplates::TOGETHER, ProcessTemplates::EACH], true) ? 'next' : '';
    }

    /** The steps still waiting when the case ends there. */
    private function stillOpen(array $trace, array $run, ProcessSandbox $sandbox, ProcessTrialCase $case): array
    {
        foreach ($run['payload']['steps'] as $nodeId => $step) {
            $isContainer = $this->opens($run['payload']['nodes'][$nodeId]) !== '';
            if ($step['status'] === 'active' && !$isContainer) {
                $trace['steps'][] = $this->line(
                    $run,
                    (string) $nodeId,
                    (int) $step['count'],
                    '',
                    ProcessClock::now(),
                    $sandbox,
                    $case,
                );
            }
        }

        return $trace;
    }

    /** @return array<string,mixed> one passage of a step, as a person reads it */
    private function line(
        array $run,
        string $nodeId,
        int $count,
        string $port,
        int $time,
        ProcessSandbox $sandbox,
        ProcessTrialCase $case,
    ): array {
        $node = $run['payload']['nodes'][$nodeId];
        $step = $run['payload']['steps'][$nodeId] ?? [];
        // The step may be at work again already: what it keeps is then another passage's.
        $step = (int) ($step['count'] ?? 1) === $count ? $step : [];
        $seen = $sandbox->steps->seen[$nodeId . '#' . $count] ?? [];
        $state = match ($port) {
            '' => self::WAITING,
            'blocked' => self::BLOCKED,
            'failed', 'skipped' => $port,
            default => self::DONE,
        };
        $hasStopped = in_array($state, [self::BLOCKED, 'failed'], true);
        $sent = $seen['sends'] ?? $step['arguments'] ?? [];
        $short = static fn (array $one): array => [
            'value' => isset($one['value']) ? mb_strimwidth((string) $one['value'], 0, self::MAX_TEXT, '…') : null,
        ] + $one;
        $ends = $case->ways($node);
        if ($node['type'] === 'action' && empty($step['task_id'])) {
            // Stopped before its call left, whatever the trial had planned for it: there is no end to choose.
            $isKept = $hasStopped && !isset($seen['sends']);
            $ends = $isKept ? [] : array_values(array_diff($ends, ['no']));
        }
        $end = $case->end($node, $count);

        return [
            'node' => ProcessTrialCase::drawn($nodeId),
            'type' => (string) $node['type'],
            'label' => self::named(ProcessSteps::filled(
                $node,
                ProcessValues::visible($run['payload']['answers'], $node),
            )),
            'turn' => $case->turn($nodeId, $count),
            'item' => (string) ($node['item'] ?? ''),
            'day' => max(0, intdiv($time - (int) $run['payload']['started_at'], 86400)),
            'state' => $state,
            'port' => $port,
            'way' => $state === self::DONE ? $this->way($node, $port) : '',
            'who' => (string) ($step['assignee_name'] ?? ''),
            'reads' => array_map($short, $seen['reads'] ?? []),
            'tool' => $node['type'] === 'action' ? (array) $node['config']['tool'] : null,
            'sends' => array_map(
                static fn (string $field, mixed $value): array => $short(['name' => $field, 'value' => $value]),
                array_map('strval', array_keys($sent)),
                array_values($sent),
            ),
            'asks' => mb_strimwidth((string) ($seen['asks'] ?? ''), 0, self::MAX_PROMPT, '…'),
            'gives' => array_map($short, $seen['gives'] ?? []),
            'reason' => $hasStopped ? (string) ($step['reason'] ?? '') : '',
            'why' => $hasStopped ? (string) ($step['reason_detail'] ?? '') : '',
            'end' => in_array($end, $ends, true) ? $end : (string) ($ends[0] ?? ''),
            'ends' => array_map(
                fn (string $one): array => ['end' => $one, 'label' => $this->way($node, $one)],
                $ends,
            ),
        ];
    }

    /** The end has no name of its own most of the time. */
    private static function named(array $node): string
    {
        $label = trim((string) $node['label']);

        return $label === '' && $node['type'] === 'end' ? __('End') : $label;
    }

    /** The way a step takes, or how it ends, in words. */
    private function way(array $node, string $port): string
    {
        if (str_starts_with($port, 'option-')) {
            return (string) (array_values((array) $node['config']['options'])[(int) substr($port, 7)] ?? '');
        }

        return match ($port) {
            'yes' => match ($node['type']) {
                'client' => p__('button', 'Answer: yes'),
                'if' => __('Yes'),
                default => p__('process', 'Approved'),
            },
            'no' => match ($node['type']) {
                'client' => p__('button', 'Answer: changes asked'),
                'if' => __('No'),
                default => p__('process', 'Refused'),
            },
            'refused' => p__('button', 'Answer: no'),
            ProcessTrialCase::DONE => p__('process-trial', 'Goes well'),
            ProcessTrialCase::MISSING => p__('process-trial', 'Gives nothing'),
            ProcessTrialCase::FAILED => p__('process-trial', 'Fails'),
            ProcessTrialCase::NOBODY => p__('process-trial', 'Nobody answers'),
            default => '',
        };
    }

    /**
     * Every way drawn, and whether a case took it.
     *
     * @param array<string,true> $followed
     * @return list<array<string,mixed>>
     */
    private function ways(array $process, array $followed): array
    {
        $nodes = array_column($process['nodes'], null, 'id');
        $case = new ProcessTrialCase(ProcessTrialCase::SUCCESS, $process);
        $ways = [];
        foreach ($process['edges'] as $edge) {
            $node = $nodes[$edge['from']];
            $ways[] = [
                'node' => (string) $edge['from'], 'port' => (string) $edge['port'],
                'label' => (string) $node['label'], 'way' => $this->way($node, (string) $edge['port']),
                'to' => self::named($nodes[$edge['to']]),
                'followed' => isset($followed[$edge['from'] . ' ' . $edge['port']]),
                // Whether the person can take it by choosing how the step ends; otherwise the data decides.
                'end' => in_array($edge['port'], $case->ways($node), true) ? (string) $edge['port'] : '',
            ];
        }

        return $ways;
    }

    /** @return list<array<string,mixed>> the names a trial gives, with the example used */
    private function data(array $process, ProcessTrialCase $case): array
    {
        $asked = array_map(static fn (array $one): array => $one + ['step' => ''], (array) ($process['ask'] ?? []));
        foreach ($process['nodes'] as $node) {
            $named = [...(array) ($node['config']['gives'] ?? []), ...(array) ($node['config']['questions'] ?? [])];
            foreach ($named as $one) {
                $asked[] = $one + ['step' => (string) $node['label']];
            }
        }
        $data = [];
        foreach ($asked as $one) {
            $one += ['type' => 'text'];
            $data[ProcessTags::key((string) $one['label'])] ??= [
                'name' => (string) $one['label'], 'type' => (string) $one['type'],
                'options' => array_values((array) ($one['options'] ?? [])),
                'step' => $one['step'], 'example' => $case->value($one, 1),
            ];
        }

        return array_values($data);
    }

    /** What the applications expect of the names sent whole in a field: a number, a day, one of a list. */
    private function fields(array $process, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $fields = [];
        foreach ($process['nodes'] as $node) {
            if ($node['type'] !== 'action') {
                continue;
            }
            try {
                $found = $this->actions->find($node['config']['tool'], $workspace, $user);
            } catch (Throwable) {
                // Told where the step stops.
                continue;
            }
            foreach ((array) ($node['config']['arguments'] ?? []) as $field => $written) {
                if (preg_match('/^\s*\{([^{}]+)\}\s*$/u', (string) $written, $name) === 1) {
                    $fields[ProcessTags::key($name[1])] ??= (array) ($found['fields'][$field] ?? []);
                }
            }
        }

        return $fields;
    }

    /** The process that starts after this one: not part of the trial, and said so. */
    private function after(array $process, string $workspaceId): string
    {
        if (empty($process['then'])) {
            return '';
        }
        try {
            return (string) $this->templates->get((string) $process['then'], $workspaceId)['payload']['name'];
        } catch (Throwable) {
            return '';
        }
    }
}
