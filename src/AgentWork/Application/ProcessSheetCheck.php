<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use Presentation\Services\ProcessActionException;
use Presentation\Services\ProcessActions;
use Presentation\Services\ProcessDrafts;
use Presentation\Services\ProcessTags;
use Presentation\Services\ProcessTemplates;
use Presentation\Validation\ValidationException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What a process sheet becomes for this person before anything is made (plan « 4 correctifs », lots B and C, 28/12):
 * what stops it, the drawing it gives, and for each step who acts, with which application and in which state.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) it reads the Agents, the applications and the process of one sheet
 * @SuppressWarnings(PHPMD.StaticAccess) the tags and the templates are read by pure helpers
 */
final class ProcessSheetCheck
{
    /** An Agent the sheet proposes, until it is made: « new:0 », by its place in the sheet. */
    public const PROPOSED = 'new:';

    public function __construct(
        private AgentDefinitions $agents,
        private ProcessDrafts $drafts,
        private ProcessTemplates $templates,
        private ?AgentConnectors $connectors = null,
        private ?McpForAgents $mcp = null,
        private ?ProcessActions $actions = null,
    ) {
    }

    /**
     * The Agents this person may give a step to: opened to them, and allowed to work alone.
     *
     * @return list<array<string,mixed>>
     */
    public function alone(WorkspaceEntity $workspace, UserEntity $user): array
    {
        return array_values(array_filter(
            $this->agents->availableFor($workspace, $user),
            self::worksAlone(...),
        ));
    }

    /** @param array<string,mixed> $agent */
    private static function worksAlone(array $agent): bool
    {
        return ($agent['automation']['enabled'] ?? false) === true;
    }

    /**
     * The same rule for a process saved without its sheet: an Agent this person cannot use is refused, unless the
     * process they change already had it.
     *
     * @param array<string,mixed> $input
     */
    public function assertAgents(WorkspaceEntity $workspace, UserEntity $user, array $input): void
    {
        $used = static fn (array $nodes): array => array_filter(array_map(
            static fn (mixed $node): string => ($node['type'] ?? '') === 'agent'
                ? (string) ($node['config']['agent_id'] ?? '')
                : '',
            $nodes,
        ));
        $asked = $used((array) ($input['nodes'] ?? []));
        if ($asked === []) {
            return;
        }
        $kept = empty($input['id']) ? [] : $used((array) (
            $this->templates->get((string) $input['id'], (string) $workspace->getId(), true)['payload']['nodes'] ?? []
        ));
        if (array_diff($asked, $kept, array_column($this->alone($workspace, $user), 'id')) !== []) {
            throw new ValidationException(
                __('Choose an Agent that is available to you and may work on its own.'),
                'nodes',
            );
        }
    }

    /**
     * What stops this sheet, told before anything is made; the first one is the reason given when it is tried anyway.
     *
     * @param array<string,mixed> $sheet as ProcessSheet::sheet() reads it, the available Agents known
     * @return list<array{code:string,status:int,message:string}>
     */
    public function problems(WorkspaceEntity $workspace, UserEntity $user, array $sheet): array
    {
        $problems = [];
        $tell = static function (string $code, string $message, int $status = 422) use (&$problems): void {
            $problems[] = ['code' => $code, 'status' => $status, 'message' => $message];
        };
        if ($sheet['process_id'] !== null) {
            try {
                $this->templates->get($sheet['process_id'], (string) $workspace->getId(), true);
            } catch (ValidationException $error) {
                $tell('process_not_found', $error->getMessage(), 404);
            }
        }
        $new = array_column($sheet['new_agents'], 'name');
        $stop = $new === [] ? null : $this->whyNotMade($workspace, $user, $sheet['new_agents']);
        if ($stop !== null) {
            $tell(...$stop);
        }
        $known = array_map(
            ProcessTags::plain(...),
            [...$new, ...array_column($this->alone($workspace, $user), 'name')],
        );
        foreach ($sheet['steps'] as $step) {
            if ($step['type'] === 'agent' && !in_array(ProcessTags::plain($step['who']), $known, true)) {
                $tell('agent_to_choose', $step['who'] === ''
                    ? __('Choose the Agent of “:step”.', [':step' => $step['label']])
                    : __(
                        'Choose an available Agent, or ask the owner to make this one: “:name”.',
                        [':name' => $step['who']],
                    ));
            }
            foreach ($step['unknown'] ?? [] as $field => $names) {
                $about = ['field' => (string) $field, 'name' => $names[0]];
                $tell(
                    'value_unknown',
                    $step['label'] . ' : ' . (new ProcessActionException('unknown', $about))->getMessage(),
                );
            }
        }

        return $problems;
    }

    /**
     * The process this sheet draws, checked as if it were published, its new Agents under an identity of their own.
     * Nothing is made: the one who confirms makes it, the trial reads it.
     *
     * @param array<string,mixed> $sheet
     * @return array<string,mixed>
     * @throws MissionException the first thing that stops it
     */
    public function draft(WorkspaceEntity $workspace, UserEntity $user, array $sheet): array
    {
        foreach ($this->problems($workspace, $user, $sheet) as $problem) {
            throw new MissionException($problem['code'], $problem['status'], $problem['message']);
        }
        $agents = array_map(
            static fn (array $agent): array => ['id' => (string) $agent['id'], 'name' => (string) $agent['name']],
            $this->alone($workspace, $user),
        );
        foreach ($sheet['new_agents'] as $index => $agent) {
            $agents[] = ['id' => self::PROPOSED . $index, 'name' => $agent['name']];
        }
        // First, nobody: a step whose Agent is not found stays without one, and is refused, where it took the first.
        $drawing = $this->drafts->draw(
            $workspace,
            $sheet['text'],
            [['id' => '', 'name' => ''], ...$agents],
            $user->getLanguage()->value,
        ) + ($sheet['process_id'] !== null ? ['id' => $sheet['process_id']] : []);
        ProcessTemplates::publishable($drawing);

        return $drawing;
    }

    /**
     * What the pane shows beside the sheet (lot C2). Read with the accounts of whoever looks; whoever launches is
     * checked again, with theirs, when the step runs.
     *
     * @param array<string,mixed> $sheet
     * @return array<string,mixed>
     */
    public function view(WorkspaceEntity $workspace, UserEntity $user, array $sheet): array
    {
        $mayMake = $this->agents->mayMake($user, $workspace);
        $agents = [];
        foreach ($this->alone($workspace, $user) as $agent) {
            $agents[] = [
                'id' => (string) $agent['id'],
                'name' => (string) $agent['name'],
            ] + $this->tools($workspace, $user, $agent);
        }
        $byName = [];
        foreach ([...$sheet['new_agents'], ...$agents] as $agent) {
            $byName[ProcessTags::plain($agent['name'])] ??= isset($agent['id']) ? $agent : [
                'new' => true,
                'name' => $agent['name'],
            ]
                + $this->tools($workspace, $user, $agent);
        }
        $steps = [];
        foreach ($sheet['steps'] as $step) {
            $steps[] = match ($step['type']) {
                'agent' => ['by' => 'agent', 'agent' => $byName[ProcessTags::plain($step['who'])] ?? null],
                'action' => ['by' => 'process'] + ($this->actions?->state($step['tool'], $workspace, $user) ?? []),
                default => null,
            };
        }

        return [
            'may_make_agents' => $mayMake,
            'agents' => $agents,
            'new_agents' => array_map(
                static fn (array $agent): array => $byName[ProcessTags::plain($agent['name'])],
                $sheet['new_agents'],
            ),
            // What a new Agent may be given: only for whoever may make one.
            'apps' => $mayMake ? $this->connectors?->offered($workspace, $user) ?? [] : [],
            'servers' => $mayMake ? $this->mcp?->statesForAgent(
                (string) $workspace->getId(),
                (string) $user->getId(),
                '',
            ) ?? [] : [],
            'steps' => $steps,
            'problems' => array_column($this->problems($workspace, $user, $sheet), 'message'),
        ];
    }

    /**
     * What an Agent may use, and in which state it is for this person.
     *
     * @param array<string,mixed> $agent
     * @return array{apps:list<array<string,mixed>>,mcp:bool,servers:list<array<string,mixed>>}
     */
    private function tools(WorkspaceEntity $workspace, UserEntity $user, array $agent): array
    {
        $accepts = AgentDefinitions::acceptsMcp($agent);
        $chosen = (array) ($agent['connector_actions'] ?? []);
        $apps = array_map(
            static fn (array $app): array => $app + ['actions' => $chosen[$app['toolkit']] ?? []],
            $this->connectors?->states($workspace, $user, (array) ($agent['connectors'] ?? [])) ?? [],
        );
        $servers = $accepts
            ? $this->mcp?->statesForAgent(
                (string) $workspace->getId(),
                (string) $user->getId(),
                (string) ($agent['id'] ?? ''),
            )
            : null;

        return ['apps' => $apps, 'mcp' => $accepts, 'servers' => $servers ?? []];
    }

    /**
     * Why these Agents cannot all be made, before the first one is.
     *
     * @param list<array<string,mixed>> $proposed
     * @return array{string,string,2?:int}|null
     */
    private function whyNotMade(WorkspaceEntity $workspace, UserEntity $user, array $proposed): ?array
    {
        $names = implode(', ', array_column($proposed, 'name'));
        try {
            $this->agents->assertMakeable($user, $workspace, array_map(
                fn (array $agent): array => $this->definition($workspace, $agent),
                $proposed,
            ));
        } catch (MissionException $error) {
            return match ($error->reason) {
                'workspace_owner_required' => ['agent_owner_required',
                    __(
                        'Choose an available Agent, or ask the owner to make this one: “:name”.',
                        [':name' => $names],
                    ), 403],
                'agent_cap_reached' => [$error->reason,
                    __('Your plan allows no more Agents. Reuse one of yours in the process, or remove one.')],
                default => [$error->reason, __('The Agent “:name” cannot be made as it stands.', [':name' => $names])],
            };
        }
        $asked = array_merge(...array_column($proposed, 'connectors'));
        $offered = $asked === [] ? [] : $this->connectors?->offered($workspace, $user) ?? [];
        $closed = array_diff($asked, array_column($offered, 'toolkit'));

        if ($closed === []) {
            return null;
        }

        return ['agent_app_unavailable', __('“:app” is not open to this workspace (open: :names).', [
            ':app' => implode(', ', $closed), ':names' => implode(', ', array_column($offered, 'toolkit')) ?: '—',
        ])];
    }

    /**
     * A proposed Agent as its definition is saved: works alone, on the first model of the plan.
     *
     * @param array<string,mixed> $agent
     * @return array<string,mixed>
     */
    public function definition(WorkspaceEntity $workspace, array $agent): array
    {
        return array_intersect_key(
            $agent,
            array_flip(['name', 'role', 'instructions', 'connectors', 'connector_actions', 'mcp']),
        ) + [
            'usage' => '',
            'model' => (string) ($this->agents->scratchModels($workspace)[0]['id'] ?? ''),
            'status' => true,
            'automation' => ['enabled' => true, 'max_credits' => $agent['run_budget']],
        ];
    }
}
