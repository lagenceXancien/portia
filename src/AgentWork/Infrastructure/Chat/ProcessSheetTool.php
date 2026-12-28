<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use AgentWork\Application\ProcessSheet;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\{ConversationEntity, MessageEntity};
use Ai\Infrastructure\Services\Tools\{CallResponse, ToolInterface};
use Billing\Domain\ValueObjects\CreditCount;
use Presentation\Services\ProcessActionException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The chat writes the sheet of a process the owner wants (lot 1, 15/11), as it writes an Agent's: it never makes
 * it, the right pane shows the sheet and the owner makes it, with the Agents and the method it needs, in one click.
 */
final class ProcessSheetTool implements ToolInterface
{
    public const KEY = 'process_sheet';

    public function __construct(private ProcessSheet $sheets, private ?\Presentation\Services\ProcessActions $actions = null)
    {
    }

    public function isEnabled(): bool
    {
        return true;
    }

    public function getDescription(): string
    {
        return 'Writes the sheet of a process (a workflow: what starts it, its steps in order, who does each, the waits '
            . 'and approvals) the person wants to set up or change, with the Agents its steps need and the method they follow. '
            . 'Call it first without a sheet: it returns how to write it. Then call it with the whole sheet each time it '
            . 'changes; the person reads it beside the chat and makes it. Nothing is created by this tool.';
    }

    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sheet' => [
                    'type' => 'object',
                    'description' => 'The whole sheet, as the guide returned by a first call says. Leave it out to read the guide.',
                    'properties' => [
                        'text' => ['type' => 'string'],
                        'process_id' => ['type' => 'string', 'description' => 'Only to change a process that exists: its id, as quoted.'],
                        'new_agents' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'name' => ['type' => 'string'], 'role' => ['type' => 'string'], 'instructions' => ['type' => 'string'],
                            'run_budget' => ['type' => 'number',
                                'description' => 'The most one run may spend, in credits, when the person gave it.'],
                            'connectors' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                                'description' => 'The codes of the applications its own job needs'
                                    . ' (outlook, googledrive…), no other.',
                            ],
                            'connector_actions' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                                'description' => 'For an application, the few actions it needs most;'
                                    . ' the others stay reachable by search.',
                            ],
                            'mcp' => [
                                'type' => 'boolean',
                                'description' => 'Whether it may use the servers of whoever launches it.',
                            ],
                        ]]],
                        'savoir_faire' => ['type' => 'object', 'properties' => [
                            'name' => ['type' => 'string'], 'when' => ['type' => 'string'], 'steps' => ['type' => 'string'],
                        ]],
                    ],
                ],
            ],
        ];
    }

    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $agents = $this->sheets->workingAlone($workspace, $user);
        $sheet = $params['sheet'] ?? null;
        if (!is_array($sheet) || $sheet === []) {
            $apps = $this->actions === null ? [] : array_column($this->actions->apps($workspace, $user), 'label');

            return new CallResponse(
                ProcessSheet::guide($agents, $apps, $this->limit($workspace, $user)),
                new CreditCount(0),
            );
        }
        $read = ProcessSheet::sheet($sheet, $agents);
        // An Action block checked against what this person connected (08/12): a wrong name comes back with the right ones.
        $wrong = $this->actions === null ? [] : $this->wrongActions($read['steps'], $workspace, $user);
        $read['notes'] = [...$read['notes'], ...$wrong];
        // What the reader could not take: the model fixes it before the person sees a sheet that would not make.
        $status = $read['name'] === '' || $read['steps'] === [] || $wrong !== [] ? 'incomplete' : 'prepared';

        $next = $status !== 'prepared' ? [] : [
            'next' => 'The person reads the whole sheet beside the chat. Answer in one or two sentences: '
                . 'what you chose for them, and what is left for them to decide. Never list its content again.'
                . ($read['new_agents'] === [] ? '' : rtrim(' ' . $this->limit($workspace, $user))),
        ];

        return new CallResponse((string) json_encode(['status' => $status, 'sheet' => $read] + $next,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), new CreditCount(0));
    }

    /** Told to the model before it proposes an Agent this person could not make (28/12). */
    private function limit(WorkspaceEntity $workspace, UserEntity $user): string
    {
        return $this->sheets->mayMakeAgents($workspace, $user) ? '' : 'This person cannot make an Agent here: give the '
            . 'Agent steps to Agents of the list. When none fits, say so: they choose another one beside the chat, or '
            . 'ask the owner of the workspace to make it.';
    }

    /** @return list<string> what is wrong in the Action blocks, with the names that would be right */
    private function wrongActions(array $steps, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $wrong = [];
        foreach ($steps as $step) {
            if (($step['type'] ?? '') !== 'action') {
                continue;
            }
            foreach ((array) ($step['unknown'] ?? []) as $field => $names) {
                foreach ($names as $name) {
                    $stop = new ProcessActionException('unknown', ['field' => (string) $field, 'name' => $name]);
                    $wrong[] = $step['label'] . ' : ' . $stop->getMessage();
                }
            }
            try {
                $found = $this->actions->find(['app' => (string) ($step['tool']['app'] ?? ''), 'action' => (string) ($step['tool']['action'] ?? '')], $workspace, $user);
            } catch (\RuntimeException $error) {
                $wrong[] = $step['label'] . ' : ' . $error->getMessage();
                continue;
            }
            $fields = array_keys($found['fields']);
            $unknown = array_diff(array_keys((array) ($step['with'] ?? [])), $fields);
            $missing = array_diff($found['required'], array_keys((array) ($step['with'] ?? [])));
            if ($unknown !== [] || $missing !== []) {
                $wrong[] = $step['label'] . ' : ' . __('fields of :action: :fields (required: :required).', [
                    ':action' => $found['label'], ':fields' => implode(', ', $fields), ':required' => implode(', ', $found['required']) ?: '—',
                ]);
            }
        }

        return $wrong;
    }

    public function getSystemInstructions(?MessageEntity $message = null): ?string
    {
        return null;
    }
}
