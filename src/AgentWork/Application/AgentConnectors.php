<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\AppStateException;
use Composio\Application\ComposioActionKind;
use Composio\Application\ComposioToolkits;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Domain\ValueObjects\ComposioConnectionState;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Http\ComposioToolkitDirectory;
use Composio\Infrastructure\Tools\ComposioToolProvider;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Les connecteurs d'une routine : Gmail, Agenda, Slack… par Composio.
 *
 * L'admin permet des connecteurs à un Agent, la personne en choisit parmi eux
 * pour sa routine (décision du 23/09), et chaque exécution reçoit leurs actions
 * avec la connexion de cette personne. Mêmes règles que le chat : forfait,
 * outils ouverts par la plateforme, écriture permise ou non, 20 actions par leur nom ; les autres
 * se trouvent par recherche (08/12).
 */
final class AgentConnectors
{
    public function __construct(
        private ComposioCatalog $catalog,
        private ComposioConnectionRepositoryInterface $connections,
        private ComposioToolkits $toolkits,
        private ComposioActionKind $kind,
        private ?ComposioToolkitDirectory $directory = null,
    ) {}

    /**
     * Ce que la plateforme et le forfait ouvrent, et si la personne l'a déjà connecté.
     *
     * @return list<array{toolkit:string,label:string,logo:?string,connected:bool}>
     */
    public function offered(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $plan = self::plan($workspace);
        if ($plan['composio'] !== true) { return []; }
        $connected = [];
        foreach ($this->connections->listForUser($workspace->getId(), $user->getId()) as $connection) {
            if ($connection->isUsable() && $connection->getConnectedAccountId() !== null) { $connected[$connection->getToolkit()] = true; }
        }

        if (!$this->toolkits->isOpenAll()) {
            // No `writes`: whether a run may write is forRun's call (a run nobody watches writes only with an approval, 07/12).
            return array_map(fn (string $toolkit) => ['toolkit' => $toolkit, 'label' => $this->toolkits->label($toolkit), 'logo' => $this->toolkits->logo($toolkit), 'connected' => isset($connected[$toolkit])],
                $this->toolkits->available());
        }

        $entries = [];
        foreach (array_keys($connected) as $toolkit) {
            if (!$this->toolkits->isAvailable($toolkit)) {
                continue;
            }
            $described = $this->toolkits->isDescribed($toolkit) ? null : $this->directory?->describe($toolkit);
            $entries[$toolkit] = [
                'toolkit' => $toolkit,
                'label' => $described['name'] ?? $this->toolkits->label($toolkit),
                'logo' => $this->toolkits->logo($toolkit) ?? ($described['logo'] ?? null),
                'connected' => true,
            ];
        }
        foreach ($this->toolkits->available() as $toolkit) {
            if (isset($entries[$toolkit])) {
                continue;
            }
            $entries[$toolkit] = [
                'toolkit' => $toolkit,
                'label' => $this->toolkits->label($toolkit),
                'logo' => $this->toolkits->logo($toolkit),
                'connected' => false,
            ];
        }
        if ($this->directory !== null) {
            try {
                foreach ($this->directory->search('')['items'] as $item) {
                    $toolkit = (string) ($item['slug'] ?? '');
                    if (
                        $toolkit === ''
                        || isset($entries[$toolkit])
                        || ($item['no_auth'] ?? false) === true
                        || !$this->toolkits->isAvailable($toolkit)
                    ) {
                        continue;
                    }
                    $entries[$toolkit] = [
                        'toolkit' => $toolkit,
                        'label' => (string) ($item['name'] ?? $this->toolkits->label($toolkit)),
                        'logo' => is_string($item['logo'] ?? null) ? $item['logo'] : null,
                        'connected' => false,
                    ];
                }
            } catch (\Throwable) {
                // Catalogue unavailable: keep connected and explicitly configured connectors.
            }
        }

        return array_values($entries);
    }

    /**
     * Each of these applications as this person has it (28/12): connected, to connect, its sign-in over, or closed.
     *
     * @param list<string> $selected
     * @return list<array{toolkit:string,label:string,logo:?string,state:string,writes:bool}>
     */
    public function states(WorkspaceEntity $workspace, UserEntity $user, array $selected): array
    {
        $plan = self::plan($workspace);

        return array_map(function (string $toolkit) use ($workspace, $user, $plan): array {
            $connection = $this->connections->findForUserAndToolkit($workspace->getId(), $user->getId(), $toolkit);

            return [
                'toolkit' => $toolkit,
                'label' => $this->toolkits->label($toolkit),
                'logo' => $this->toolkits->logo($toolkit),
                'state' => match (true) {
                    !$plan['composio'], !$this->toolkits->isAvailable($toolkit) => AppStateException::PLAN,
                    $connection === null,
                    $connection->getState() === ComposioConnectionState::PENDING => AppStateException::TO_CONNECT,
                    !$connection->isUsable() => AppStateException::EXPIRED,
                    default => 'connected',
                },
                'writes' => $plan['composio_write'] && $this->toolkits->allowsWriting($toolkit),
            ];
        }, array_values(array_filter($selected, 'is_string')));
    }

    /**
     * Les actions des connecteurs choisis, prêtes à rejoindre les outils d'une
     * exécution, chacune liée à la connexion de la personne. Un connecteur que
     * l'admin a retiré à l'Agent, que la plateforme a fermé ou que la personne
     * a déconnecté disparaît sans faire échouer le travail.
     *
     * @param list<string> $allowed  ceux que l'admin permet à l'Agent
     * @param list<string> $selected ceux que la routine a choisis
     * @return array{tools: array<string,array<string,mixed>>, connections: array<string,array{connection_id:string}>}
     */
    /**
     * @param array<string,list<string>> $only the actions the Agent's sheet ticked, per toolkit; a toolkit absent keeps them all
     * @param bool $askWrites a run nobody watches (a routine, a process step): it may write, but each write waits for a
     *                        person's approval, whatever the person chose for that action (verrou 1, 07/12). Before, it
     *                        only read: an Agent working alone could fill no CRM, no Drive, no sheet.
     */
    public function forRun(WorkspaceEntity $workspace, UserEntity $user, array $allowed, array $selected, bool $writable = true, array $only = [], bool $askWrites = false): array
    {
        $result = ['tools' => [], 'connections' => []];
        $plan = self::plan($workspace);
        if ($plan['composio'] !== true) { return $result; }
        $priority = array_flip(ComposioToolProvider::MAIL_ACTIONS);
        $apps = [];

        foreach (array_values(array_intersect($selected, $allowed)) as $toolkit) {
            if (!$this->toolkits->isAvailable($toolkit)) { continue; }
            $connection = $this->connections->findForUserAndToolkit($workspace->getId(), $user->getId(), $toolkit);
            if (!$connection || !$connection->isUsable() || $connection->getConnectedAccountId() === null) { continue; }
            // Outlook sent without anyone reading (recette t07, 30/09): a run nobody watches now writes only with an approval ($askWrites).
            $writes = $writable && $plan['composio_write'] === true && $this->toolkits->allowsWriting($toolkit);
            try { $actions = $this->catalog->actions($toolkit); }
            catch (\Throwable $error) { error_log('routine connector ' . $toolkit . ': ' . $error->getMessage()); continue; }
            $actions = $connection->offerOrder($actions, $priority);

            $offered = 0;
            $reachable = 0;
            foreach ($actions as $action) {
                $readOnly = $this->kind->isReadOnly($action['slug'], $action['read_only']);
                if (!$readOnly && !$writes) { continue; }
                // An action the person refused (« Jamais », k07) stays refused when an Agent acts with their account,
                // and one set to « Requires approval » waits for them, even a read (27/10).
                $permission = $connection->permission($action['slug'], $readOnly);
                if ($permission === \Composio\Domain\Entities\ComposioConnectionEntity::NEVER) { continue; }
                ++$reachable;
                if (is_array($only[$toolkit] ?? null) && !in_array($action['slug'], $only[$toolkit], true)) { continue; }
                if (++$offered > ComposioToolProvider::MAX_ACTIONS_PER_TOOLKIT) { break; }
                $name = ComposioToolProvider::key($action['slug']);
                $result['tools'][$name] = ['handler' => 'composio', 'slug' => $action['slug'], 'label' => $this->toolkits->label($toolkit) . ' · ' . $action['slug'],
                    'description' => (string) $action['description'], 'parameters' => $action['parameters'], 'read_only' => $readOnly, 'credits' => 0,
                    'asks' => $permission === \Composio\Domain\Entities\ComposioConnectionEntity::ASK || (!$readOnly && $askWrites)];
                $result['connections'][$name] = ['connection_id' => (string) $connection->getId()];
            }
            // What is not offered by name (past the 20, or not ticked on the Agent's sheet: a starting point, Yves 08/12)
            // stays reachable by search, for any application.
            if ($reachable > min($offered, ComposioToolProvider::MAX_ACTIONS_PER_TOOLKIT)) {
                $apps[$toolkit] = ['label' => $this->toolkits->label($toolkit), 'writes' => $writes];
                $result['connections'][self::APP . $toolkit] = ['connection_id' => (string) $connection->getId()];
            }
        }

        return self::withSearch($result, $apps);
    }

    public const FIND = 'find_app_action';
    public const READ = 'read_with_app';
    public const ACT = 'act_in_app';
    /** The connection of an application reached by search, in the work's connections. */
    public const APP = 'app:';
    public const LABELS = [self::FIND => 'Chercher une action dans un logiciel', self::READ => 'Lire dans un logiciel', self::ACT => 'Agir dans un logiciel'];

    /**
     * Like Claude Code's deferred tools (08/12, Yves: « généralisé peu importe l'outil »): the Agent finds any action of
     * an application it holds, then reads with it, or acts with it after the person's approval, every time.
     *
     * @param array{tools: array<string,array>, connections: array<string,array>} $result
     * @param array<string,array{label:string,writes:bool}> $apps
     */
    public static function withSearch(array $result, array $apps): array
    {
        if ($apps === []) { return $result; }
        $names = implode(', ', array_map(static fn (string $app, array $one): string => $app . ' (' . $one['label'] . ')', array_keys($apps), $apps));
        $app = ['type' => 'string', 'enum' => array_keys($apps), 'description' => 'The application.'];
        $run = ['type' => 'object', 'properties' => ['app' => $app, 'action' => ['type' => 'string', 'description' => 'The action ID that find_app_action gave.'],
            'arguments' => ['type' => 'object', 'description' => 'Its arguments, as its parameters say.'],
            // Like the door's « what » (15/11): the approval card says it as is (08/12, Yves: « la carte devrait le dire directement »).
            'what' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 140, 'description' => 'What this does, in one short sentence for the person, in their language, '
                . 'naming the thing it acts on, without any ID (e.g. « Supprimer le brouillon « Essai ACME » »).']], 'required' => ['app', 'action', 'arguments', 'what']];
        $result['tools'][self::FIND] = ['handler' => 'app_find', 'label' => self::LABELS[self::FIND], 'read_only' => true, 'credits' => 0, 'apps' => $apps,
            'description' => "Your tools hold only part of what these applications can do: {$names}. When the action you need is not among your tools "
                . '(delete, move, archive, share…), search here, in English words such as « delete message »: you get the ID of each action, whether it only reads, and its parameters.',
            'parameters' => ['type' => 'object', 'properties' => ['app' => $app, 'query' => ['type' => 'string', 'description' => 'What the action does, in English.']],
                'required' => ['app', 'query'], 'additionalProperties' => false]];
        $result['tools'][self::READ] = ['handler' => 'app_action', 'label' => self::LABELS[self::READ], 'read_only' => true, 'credits' => 0, 'apps' => $apps,
            'description' => 'Run an action found with find_app_action that only reads.', 'parameters' => $run];
        if (array_filter(array_column($apps, 'writes')) !== []) {
            $result['tools'][self::ACT] = ['handler' => 'app_action', 'label' => self::LABELS[self::ACT], 'read_only' => false, 'asks' => true, 'credits' => 0, 'apps' => $apps,
                'description' => 'Run an action found with find_app_action that changes something, or that the person wants to approve: the person approves it first.', 'parameters' => $run];
        }

        return $result;
    }

    /**
     * The actions that best match a few English words, those the person refused left out.
     *
     * @param list<array{slug:string,description:string,parameters:array,read_only:bool}> $actions
     * @return list<array{action:string,read_only:bool,description:string,parameters:array}>
     */
    public static function search(array $actions, string $query, int $limit = 8): array
    {
        $words = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower($query)) ?: [], static fn (string $word): bool => strlen($word) >= 3));
        $scored = [];
        foreach ($actions as $action) {
            $name = strtolower(str_replace('_', ' ', $action['slug']));
            $text = $name . ' ' . strtolower($action['description']);
            $score = 0;
            foreach ($words as $word) { $score += (str_contains($name, $word) ? 2 : 0) + (str_contains($text, $word) ? 1 : 0); }
            if ($score > 0) { $scored[] = [$score, $action]; }
        }
        usort($scored, static fn (array $a, array $b): int => [$b[0], strlen($a[1]['slug'])] <=> [$a[0], strlen($b[1]['slug'])]);

        return array_map(static fn (array $one): array => ['action' => $one[1]['slug'], 'read_only' => $one[1]['read_only'],
            'description' => mb_strimwidth((string) $one[1]['description'], 0, 300, '…'), 'parameters' => $one[1]['parameters']], array_slice($scored, 0, $limit));
    }

    /**
     * The actions an Agent's sheet offers to tick for a toolkit, in the order a run offers them (14/11).
     *
     * @return list<array{slug: string, read_only: bool, description: string}>
     */
    public function actionsOf(string $toolkit): array
    {
        $priority = array_flip(ComposioToolProvider::MAIL_ACTIONS);
        $actions = $this->catalog->actions($toolkit);
        usort($actions, static fn (array $a, array $b): int => [$priority[$a['slug']] ?? PHP_INT_MAX, $a['slug']] <=> [$priority[$b['slug']] ?? PHP_INT_MAX, $b['slug']]);

        return array_map(fn (array $action): array => [
            'slug' => $action['slug'],
            'read_only' => $this->kind->isReadOnly($action['slug'], $action['read_only']),
            'description' => mb_strimwidth(preg_split('/(?<=\.)\s/', (string) $action['description'])[0] ?? '', 0, 160, '…'),
        ], $actions);
    }

    /**
     * The connectors a routine asked for that would not reach this run (t07, 06/10): without them it only answers
     * « not done », six mornings in a row for an unplugged Gmail. Same rule as forRun().
     *
     * @return list<string> their names, as the person reads them
     */
    public function missing(WorkspaceEntity $workspace, UserEntity $user, array $selected): array
    {
        $composio = self::plan($workspace)['composio'] === true;
        $missing = array_filter($selected, function ($toolkit) use ($composio, $workspace, $user): bool {
            if (!is_string($toolkit) || !$composio || !$this->toolkits->isAvailable($toolkit)) { return true; }
            $connection = $this->connections->findForUserAndToolkit($workspace->getId(), $user->getId(), $toolkit);
            return !$connection || !$connection->isUsable() || $connection->getConnectedAccountId() === null;
        });

        return array_values(array_map(fn ($toolkit) => is_string($toolkit) ? $this->toolkits->label($toolkit) : '?', $missing));
    }

    /** @return array{composio:bool,composio_write:bool} */
    private static function plan(WorkspaceEntity $workspace): array
    {
        $tools = $workspace->getSubscription()?->getPlan()->getConfig()->tools ?? [];

        return ['composio' => ($tools['composio'] ?? false) === true, 'composio_write' => ($tools['composio_write'] ?? false) === true];
    }
}
