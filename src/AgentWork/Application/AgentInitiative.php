<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Chat\WorkflowThread;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Psr\Container\ContainerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What an Agent sets going besides its own work (lot 6, 25/12): a reminder, a Routine it proposes, a work it hands to
 * another Agent. The first says nothing before its hour; the two others start only when the person agrees, on a card
 * that shows what each run or the work may spend.
 */
final class AgentInitiative
{
    public const REMIND = 'remind_person';
    public const ROUTINE = 'propose_routine';
    public const ENTRUST = 'entrust_to_agent';
    public const ALL = [self::REMIND, self::ROUTINE, self::ENTRUST];
    public const LABELS = [
        self::REMIND => 'Programmer un rappel',
        self::ROUTINE => 'Proposer une Routine',
        self::ENTRUST => 'Confier un travail à un autre Agent',
    ];

    /** The services that start works need this one through the tools: they are asked for when used. */
    public function __construct(
        private MissionStore $store,
        private MissionAccess $access,
        private AgentReminders $reminders,
        private ContainerInterface $container,
    ) {
    }

    /** @return list<string> what this work's Agent is offered */
    public static function offered(array $mission): array
    {
        $payload = $mission['payload'];
        if (($payload['created_by_trigger'] ?? '') === 'agent_test') {
            return [];
        }
        // A work an Agent received is not passed on again: two Agents could hand it to each other without end.
        return isset($payload['handed_by']) ? [self::REMIND, self::ROUTINE] : self::ALL;
    }

    /** @return array<string,mixed> */
    public static function tool(string $name): array
    {
        $when = ['type' => 'string', 'maxLength' => 25];
        [$what, $required, $properties] = match ($name) {
            self::REMIND => [
                'Programme un rappel pour la personne : à l’heure dite, Portia le lui dit dans ses avis, par e-mail et '
                    . 'dans cette conversation. Rien d’autre ne se passe et rien n’est dépensé. Pour qu’un travail '
                    . 'soit fait à cette heure-là, propose plutôt une Routine. at est l’heure de la personne '
                    . '(AAAA-MM-JJTHH:MM), repeat le répète. Pour annuler un rappel, donne son id dans cancel ; sans '
                    . 'rien, tu lis ceux qui restent à venir.',
                [],
                [
                    'text' => ['type' => 'string', 'maxLength' => 500],
                    'at' => $when,
                    'repeat' => ['type' => 'string', 'enum' => AgentReminders::REPEATS],
                    'cancel' => ['type' => 'string', 'minLength' => 36, 'maxLength' => 36],
                ],
            ],
            self::ROUTINE => [
                'Propose à la personne une Routine : un travail que tu feras seul, une fois à une heure donnée (once) '
                    . 'ou à chaque échéance. Sers-t’en quand elle le demande (« fais-le demain à 9 h », « chaque '
                    . 'lundi »), ou de toi-même, une seule fois, quand elle refait manifestement la même demande. Une '
                    . 'carte s’affiche : rien ne tourne avant qu’elle active, et elle y choisit le budget. task est '
                    . 'la consigne complète de chaque passage, qui se comprend seule. first_run est l’heure de la '
                    . 'personne (AAAA-MM-JJTHH:MM). Ne donne until et budget_credits que si elle les a fixés.',
                ['task', 'label', 'every', 'first_run'],
                [
                    'task' => ['type' => 'string', 'maxLength' => 20000],
                    'label' => ['type' => 'string', 'maxLength' => 120],
                    'every' => ['type' => 'string', 'enum' => AgentSchedules::PROPOSED],
                    'first_run' => $when,
                    'until' => ['type' => 'string', 'maxLength' => 10],
                    'budget_credits' => ['type' => 'number', 'exclusiveMinimum' => 0],
                ],
            ],
            default => [
                'Confie un travail à un autre Agent de l’espace, quand il en a le métier, les outils ou les accès et '
                    . 'pas toi. La personne voit la carte (l’Agent, la consigne, le budget maximum) et décide ; s’il '
                    . 'part, sa réponse arrive dans cette conversation sans repasser par toi. agent est son nom exact, '
                    . 'pris dans la liste du contexte. task se comprend seule : le but, ce qui est déjà fait, ce qu’il '
                    . 'doit remettre ; tes documents et tes livrables partent avec. Ne confie pas ce que tu sais '
                    . 'faire, et ne confie pas deux fois la même chose.',
                ['agent', 'task', 'budget_credits'],
                [
                    'agent' => ['type' => 'string', 'maxLength' => 200],
                    'task' => ['type' => 'string', 'maxLength' => 20000],
                    'budget_credits' => ['type' => 'number', 'exclusiveMinimum' => 0],
                ],
            ],
        };

        return [
            'handler' => 'initiative', 'read_only' => false, 'credits' => 0, 'label' => self::LABELS[$name],
            // A reminder is undone in one gesture and a Routine waits for « Activer »; a work spends: always asked.
            'preauthorized' => $name !== self::ENTRUST, 'asks' => $name === self::ENTRUST,
            'description' => $what,
            'parameters' => [
                'type' => 'object', 'required' => $required, 'additionalProperties' => false,
                'properties' => $properties,
            ],
        ];
    }

    public function run(array $mission, string $name, array $arguments, string $operation): array
    {
        return match ($name) {
            self::REMIND => $this->remind($mission, $arguments, $operation),
            self::ROUTINE => $this->propose($mission, $arguments, $operation),
            default => $this->entrust($mission, $arguments, $operation),
        };
    }

    /** Nobody is asked to allow what cannot happen: the Agent learns it before the card (real trial of 25/12). */
    public function check(array $mission, string $name, array $arguments): void
    {
        if ($name !== self::ENTRUST) {
            return;
        }
        $this->named($mission, (string) ($arguments['agent'] ?? ''));
        [$workspace] = $this->access->identities($mission);
        $left = MissionBilling::available($workspace);
        if ($left !== null && (float) ($arguments['budget_credits'] ?? 0) > $left) {
            $detail = sprintf('Il reste %s crédits à l’espace.', round($left, 2));
            throw new MissionException('credit_cap_exceeds_balance', 402, $detail);
        }
    }

    /** The other Agents this work's person may call on, for the Agent to know who does what. */
    public function colleagues(array $mission): string
    {
        if (!in_array(self::ENTRUST, self::offered($mission), true)) {
            return '';
        }
        $lines = [];
        foreach (array_slice($this->others($mission), 0, 20) as $agent) {
            $about = trim((string) ($agent['usage'] ?? '')) ?: trim((string) ($agent['description'] ?? ''));
            $lines[] = '- ' . $agent['name'] . ($about === '' ? '' : ' : ' . mb_substr($about, 0, 200));
        }

        return $lines === [] ? '' : "Les autres Agents de l’espace, à qui tu peux confier un travail :\n"
            . implode("\n", $lines);
    }

    private function remind(array $mission, array $arguments, string $operation): array
    {
        [$workspace, $person] = [$mission['workspace_id'], $mission['owner_id']];
        if (isset($arguments['cancel'])) {
            return $this->reminders->cancel($workspace, $person, (string) $arguments['cancel']);
        }
        if (!isset($arguments['text']) && !isset($arguments['at'])) {
            return ['reminders' => $this->reminders->of($workspace, $person)];
        }

        // « Rappelle-moi » said by a colleague reaches the work's owner: the Agent is told whom it reminds.
        return $this->reminders->plan($workspace, $person, $arguments, $mission['payload']['timezone'] ?? null, [
            'conversation_id' => $mission['payload']['conversation_id'] ?? null,
            'agent' => $mission['payload']['configuration']['agent_label'] ?? null,
        ], 'reminder:' . $operation) + ['for' => $this->access->firstName($person)];
    }

    private function propose(array $mission, array $arguments, string $operation): array
    {
        [$workspace, $person] = $this->access->identities($mission);
        $payload = $mission['payload'];
        $proposal = $this->container->get(AgentSchedules::class)->propose($workspace, $person, [
            'agent_id' => $payload['configuration']['agent_definition_id'] ?? '',
            'conversation_id' => $payload['conversation_id'] ?? null,
            'sources' => $payload['sources'] ?? [],
        ] + (isset($arguments['budget_credits']) ? ['credit_cap' => $arguments['budget_credits']] : [])
            + $arguments, 'agent-routine:' . $operation);

        return ['status' => 'awaiting_confirmation', 'schedule_id' => $proposal['id']]
            + array_intersect_key($proposal, array_flip(['agent', 'every', 'first_run', 'until', 'credit_cap']))
            + ['defaults' => array_keys(array_filter([
                'until' => ($arguments['until'] ?? '') === '',
                'budget' => !isset($arguments['budget_credits']),
            ]))];
    }

    private function entrust(array $mission, array $arguments, string $operation): array
    {
        [$workspace, $person] = $this->access->identities($mission);
        $payload = $mission['payload'];
        $agent = $this->named($mission, (string) $arguments['agent']);
        $made = [];
        foreach ($this->store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
            if ($artifact['status'] === 'done' && isset($artifact['payload']['document_id'])) {
                $id = $artifact['payload']['document_id'];
                $made[$id] = ['type' => 'library_item', 'id' => $id];
            }
        }
        $sources = [...($payload['sources'] ?? []), ...array_values($made)];
        $work = $this->start($workspace, $person, [
            'agent_id' => $agent['id'],
            'prompt' => trim((string) $arguments['task']) . "\n\n(Confié par l’Agent « "
                . ($payload['configuration']['agent_label'] ?? 'Agent') . ' », avec l’accord de la personne.)',
            'sources' => array_values(array_unique(array_slice($sources, 0, 50), SORT_REGULAR)),
            'credit_cap' => (float) $arguments['budget_credits'],
            'timezone' => $payload['timezone'] ?? null,
            'handed_by' => $mission['id'],
        ], $payload['conversation_id'] ?? null, (string) $arguments['task'], 'entrust:' . $operation);

        return ['status' => 'started', 'agent' => $agent['name'], 'mission_id' => $work['id']];
    }

    /**
     * Starts an Agent's work the person agreed to, with its card at the end of their conversation. Asked again with the
     * same key, it finds the same work and the same card.
     *
     * @param array<string,mixed> $input
     */
    public function start(
        WorkspaceEntity $workspace,
        UserEntity $person,
        array $input,
        ?string $conversation,
        string $task,
        string $key,
    ): array {
        $input += ['accept_credit_cap' => true] + ($conversation === null ? [] : ['conversation_id' => $conversation]);
        $work = $this->container->get(MissionService::class)->create($workspace, $person, $input, $key, 'chat');
        $posted = $this->store->byKey('automation_post', $work['workspace_id'], $work['id']);
        if ($conversation !== null && $posted === null) {
            $made = $work['payload']['configuration'] + ['agent_label' => 'Agent', 'agent_definition_id' => null];
            $this->container->get(WorkflowThread::class)
                ->agentCard($conversation, $work['id'], $made['agent_label'], $task, $made['agent_definition_id']);
            $this->store->create('automation_post', $work['workspace_id'], $work['owner_id'], $work['id'], [
                'conversation_id' => $conversation,
            ], $work['id'], 'done');
        }

        return $work;
    }

    private function named(array $mission, string $asked): array
    {
        $names = [];
        $name = mb_strtolower((string) preg_replace('/^[\s@«"]+|[\s»"]+$/u', '', $asked));
        foreach ($this->others($mission) as $agent) {
            if ($asked === $agent['id'] || $name === mb_strtolower($agent['name'])) {
                return $agent;
            }
            $names[] = $agent['name'];
        }
        throw new MissionException('agent_not_available', 404, $names === []
            ? 'Aucun autre Agent n’est ouvert à cette personne.'
            : 'Agents disponibles : ' . implode(', ', $names) . '.');
    }

    /** @return list<array<string,mixed>> */
    private function others(array $mission): array
    {
        [$workspace, $person] = $this->access->identities($mission);
        $own = $mission['payload']['configuration']['agent_definition_id'] ?? null;
        $agents = $this->container->get(AgentDefinitions::class)->availableFor($workspace, $person);

        return array_values(array_filter($agents, static fn (array $agent): bool => $agent['id'] !== $own));
    }
}
