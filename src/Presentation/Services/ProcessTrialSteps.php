<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\MissionTools;
use AgentWork\Infrastructure\Persistence\MissionStore;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The steps of a trial (lot D1, 28/12): those of a real run, except that an Agent and an application answer what the
 * case says, without being called. What each passage of a step read, sent and gave is noted for the person to read.
 */
class ProcessTrialSteps extends ProcessSteps
{
    public ProcessTrialCase $case;
    /** The records of the trial, kept in memory. */
    public MissionStore $records;
    /** @var array<string,array<string,mixed>> what each passage did, by « block#count » */
    public array $seen = [];

    /** The Agents of the trial are checked with the sheet: those it proposes do not exist yet. */
    public function assertAgents(array $nodes, WorkFolderEntity $folder, UserEntity $launcher): void
    {
    }

    public function start(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $nodeId = (string) $node['id'];
        $count = (int) ($run['payload']['steps'][$nodeId]['count'] ?? 1);
        $this->case->turn($nodeId, $count);
        $this->seen[$nodeId . '#' . $count] = [
            'reads' => ProcessValues::read($run['payload']['nodes'][$nodeId] ?? $node, $run['payload']),
        ];

        return parent::start($run, $node, $folder, $launcher);
    }

    public function passOn(array $run, array $node, array $step, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        // Whose passage it is: the call below only knows the block.
        $this->seen[$node['id'] . '#' . (int) ($step['count'] ?? 1)]['allowed'] = true;

        return parent::passOn($run, $node, $step, $folder, $launcher);
    }

    public function handedOn(array $node, array $step, WorkFolderEntity $folder): array
    {
        $given = parent::handedOn($node, $step, $folder);
        $this->seen[$node['id'] . '#' . (int) ($step['count'] ?? 1)]['gives'] = array_map(
            static fn (array $one): array => ['name' => (string) $one['label'], 'value' => (string) $one['value']],
            $given,
        );

        return $given;
    }

    protected function callAction(array $node, array $arguments, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $passage = $this->lastPassage((string) $node['id']);
        $this->seen[$passage]['sends'] = $arguments;
        $count = (int) substr((string) strrchr($passage, '#'), 1);
        $end = $this->case->end($node, $count);
        if ($end === ProcessTrialCase::FAILED) {
            throw new RuntimeException(__('The application did not answer (simulated outage).'));
        }
        $answer = [];
        if ($end === ProcessTrialCase::MISSING) {
            return $answer;
        }
        // The answer in the shape the application gives it: the block then reads its own fields in it.
        foreach ((array) ($node['config']['gives'] ?? []) as $one) {
            $value = $this->case->value(['type' => 'text'] + $one, $this->case->turn((string) $node['id'], $count));
            $place = &$answer;
            foreach (explode('.', trim((string) $one['path'])) as $part) {
                $place = is_array($place) ? $place : [];
                $place = &$place[$part];
            }
            $place = $value === '' ? null : $value;
            unset($place);
        }

        return $answer;
    }

    protected function createAgentMission(
        WorkspaceEntity $workspace,
        UserEntity $owner,
        array $input,
        string $key,
    ): array {
        preg_match('/^process:[^:]+:(.+):(\d+)$/', $key, $found);
        $node = ['id' => $found[1], 'type' => 'agent', 'config' => ['gives' => $input['gives'] ?? []]];
        $end = $this->case->end($node, (int) $found[2]);
        $turn = $this->case->turn($found[1], (int) $found[2]);
        $this->seen[$found[1] . '#' . $found[2]]['asks'] = (string) $input['prompt'];
        $isFailed = $end === ProcessTrialCase::FAILED;
        [$where, $who] = [(string) $workspace->getId(), (string) $owner->getId()];
        $mission = $this->records->create('mission', $where, $who, $key, [
            'configuration' => [],
            'failure_reason' => $isFailed ? __('The Agent could not finish (simulated failure).') : '',
        ], status: $isFailed ? 'failed' : 'succeeded');
        $results = [];
        foreach ($isFailed || $end === ProcessTrialCase::MISSING ? [] : $input['gives'] ?? [] as $one) {
            $value = $this->case->value($one, $turn);
            if ($value !== '') {
                $results[] = ['name' => $one['label'], 'value' => $value];
            }
        }
        if ($results !== []) {
            // Checked as what a real Agent hands on: a choice is one of its options, a day a real day.
            $this->records->create('operation', $where, $who, $key . ':results', [
                'name' => MissionTools::RESULTS,
                'result' => ['output' => json_encode([
                    'handed_on' => MissionTools::handedOn($input['gives'], ['results' => $results]),
                ])],
            ], $mission['id'], 'done');
        }

        return $mission;
    }

    /** The passage at work of a block: the last one that started. */
    private function lastPassage(string $nodeId): string
    {
        $passages = array_filter(
            array_keys($this->seen),
            static fn (string $passage): bool => str_starts_with($passage, $nodeId . '#'),
        );

        return (string) (end($passages) ?: $nodeId . '#1');
    }
}
