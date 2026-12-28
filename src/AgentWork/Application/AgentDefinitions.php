<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\{AuthorizationMode, MissionException, Provider};
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Presentation\AccessControls\WorkFolderAccessControl;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Administrative agent definitions. Provider secrets stay in the existing integrations settings.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
final class AgentDefinitions
{
    private const KIND = 'agent_definition';
    private const SCOPE = 'platform';
    /** The workspace that owns the Agent, when its owner made it (11/11); absent, it is the platform's. */
    public const HOME = 'owner_workspace_id';
    /** What an owner's Agent takes from its starting model, never from the owner's form (11/11). */
    private const FROM_MODEL = [
        'provider', 'model', 'resources', 'environment', 'modes', 'default_mode', 'asks_budget', 'connectors',
        'mcp', 'outcome', 'allowed_hosts', 'portia_access', 'gestures', 'gestures_ask', 'run_budget', 'connector_actions',
    ];
    private ?AgentAudience $audience = null;

    public function __construct(private MissionStore $store, private AgentComposition $composition,
        private ?WorkspaceModelAccessService $models = null, private ?MissionAdministration $engines = null,
        private ?WorkFolderRepositoryInterface $folders = null,
        private ?WorkFolderAccessControl $folderAccess = null) {}

    /** @return list<array<string,mixed>> */
    public function all(UserEntity $user): array
    {
        $this->reader($user);

        return array_map($this->present(...), iterator_to_array($this->store->all(self::KIND, self::SCOPE)));
    }

    /**
     * The mission launcher only needs a safe, immutable summary.  It never
     * receives provider configuration or credentials from this catalogue.
     * Model-plan access is still checked when the mission is created.
     *
     * @return list<array{id:string,name:string,usage:string,provider:string,model:string}>
     */
    public function available(): array
    {
        $agents = [];
        foreach ($this->store->all(self::KIND, self::SCOPE) as $row) {
            if ($row['status'] !== 'active' || !is_array($row['payload'] ?? null)) { continue; }
            try { $resolved = $this->resolveForMission($row['id']); }
            catch (MissionException) { continue; }
            $definition = $resolved['definition'];
            $agents[] = [
                'id' => $resolved['id'],
                'name' => (string) $definition['name'],
                'usage' => (string) ($definition['usage'] ?? ''),
                'avoid' => (string) ($definition['avoid'] ?? ''),
                'description' => (string) ($definition['description'] ?? ''),
                // Son visage dans le chat (25/09, comme les agents d'Atoms).
                'role' => (string) ($definition['role'] ?? ''),
                'avatar' => $definition['avatar'] ?? null,
                'provider' => (string) $definition['provider'],
                'model' => (string) $definition['model'],
                'modes' => self::modes($definition),
                'default_mode' => self::defaultMode($definition),
                'workspace_ids' => $definition['workspace_ids'] ?? [],
                'connectors' => $definition['connectors'] ?? [],
                'mcp' => ['accepts' => self::acceptsMcp($definition)],
                'automation' => self::automation($definition),
                'asks_budget' => self::asksBudget($definition),
                // Son modèle Claude sait consolider une mémoire (Dreams).
                'dreams' => ($resolved['execution_profile']['profile']['anthropic']['dreams'] ?? false) === true,
            ];
        }

        return $agents;
    }

    /**
     * @param array<mixed> $input toolkit => the action slugs ticked
     * @param list<string> $connectors the toolkits the Agent may use
     * @return array<string,list<string>> only the Agent's own toolkits; a toolkit left out keeps all its actions
     */
    private static function connectorActions(array $input, array $connectors): array
    {
        $kept = [];
        $allowed = array_map(static fn ($slug) => strtolower(trim((string) $slug)), $connectors);
        foreach ($input as $toolkit => $slugs) {
            $toolkit = strtolower(trim((string) $toolkit));
            if (!in_array($toolkit, $allowed, true) || !is_array($slugs)) {
                continue;
            }
            $kept[$toolkit] = array_values(array_unique(array_filter(array_map(
                static fn ($slug) => strtoupper(trim((string) $slug)), $slugs), static fn (string $slug): bool => $slug !== '')));
        }

        return $kept;
    }

    /**
     * Les Agents qu'un espace peut mobiliser : ouverts à cet espace et dont le
     * modèle est dans son forfait. Le contrôle est répété au lancement, car
     * l'un comme l'autre peut changer entre l'affichage et la demande.
     *
     * @return list<array{id:string,name:string,usage:string,description:string,provider:string,model:string,modes:list<string>,default_mode:string}>
     */
    public function availableFor(WorkspaceEntity $workspace, ?UserEntity $user = null): array
    {
        $agents = [];
        foreach ($this->available() as $agent) {
            if (!self::opensTo($agent, $workspace)) { continue; }
            // Without a person, the workspace's own list (connectors); with one, only what the owner opened to them.
            if ($user !== null && !$this->audience()->allows($workspace, $user, (string) $agent['id'])) {
                continue;
            }
            if ($this->models !== null && !$this->models->isAccessible($workspace, $agent['model'], offStillRuns: true)) { continue; }
            unset($agent['workspace_ids']);
            $agents[] = $agent;
        }

        return $agents;
    }

    /**
     * Le mode d'une demande, dans les limites posées par l'administration.
     *
     * Sans choix, c'est le mode par défaut de l'Agent. Un automatisme part
     * sans personne devant l'écran : il lui faut « Accès complet », et
     * l'Agent doit l'autoriser.
     */
    public static function authorizationMode(array $definition, mixed $requested, bool $unattended): string
    {
        // Travailler sans témoin, c'est être « Automatisable » : l'admin le décide Agent
        // par Agent (23/09), indépendamment du mode « Accès complet » offert dans le chat.
        if ($unattended) {
            if (!self::automation($definition)['enabled']) { throw new MissionException('agent_unattended_not_allowed', 403); }
            return AuthorizationMode::acceptUnattended($requested);
        }
        $modes = self::modes($definition);
        $mode = $unattended
            ? AuthorizationMode::acceptUnattended($requested)
            : AuthorizationMode::accept($requested, self::defaultMode($definition));
        if (!in_array($mode, $modes, true)) {
            throw new MissionException($unattended ? 'agent_unattended_not_allowed' : 'authorization_mode_not_allowed', 403);
        }

        return $mode;
    }

    /** The same, for a work already under way. */
    public function modeOf(string $agentId, mixed $requested): string
    {
        return self::authorizationMode($this->store->get($agentId, self::SCOPE)['payload'], $requested, false);
    }

    /**
     * Ce que l'admin permet à cet Agent dans les routines : être automatisé, un
     * budget maximum par exécution, le rythme horaire. Un Agent d'avant ce réglage
     * reste automatisable s'il autorisait l'accès complet, comme avant.
     *
     * @return array{enabled:bool,max_credits:?float,hourly:bool}
     */
    public static function automation(array $definition): array
    {
        $automation = $definition['automation'] ?? null;
        if (!is_array($automation)) {
            return ['enabled' => in_array(AuthorizationMode::BYPASS, self::modes($definition), true), 'max_credits' => null, 'hourly' => false];
        }
        $max = $automation['max_credits'] ?? null;

        return ['enabled' => ($automation['enabled'] ?? false) === true, 'max_credits' => is_numeric($max) && (float) $max > 0 ? (float) $max : null,
            'hourly' => ($automation['hourly'] ?? false) === true];
    }

    /**
     * La carte budget + « Lancer » du chat, en « Demander mon accord » : l'admin
     * l'active Agent par Agent (25/09, fermée par défaut). Sans elle, l'Agent part
     * avec l'estimation pour plafond, et demande toujours avant chaque modification.
     */
    public static function asksBudget(array $definition): bool
    {
        return ($definition['asks_budget'] ?? false) === true;
    }

    /** @return list<string> */
    private static function modes(array $definition): array
    {
        $modes = array_values(array_intersect(AuthorizationMode::OFFERED, $definition['modes'] ?? AuthorizationMode::OFFERED));
        return $modes ?: [AuthorizationMode::DEFAULT];
    }

    private static function defaultMode(array $definition): string
    {
        $modes = self::modes($definition);
        $default = $definition['default_mode'] ?? AuthorizationMode::DEFAULT;
        return in_array($default, $modes, true) ? $default : $modes[0];
    }

    private static function opensTo(array $definition, WorkspaceEntity $workspace): bool
    {
        $scope = $definition['workspace_ids'] ?? [];
        return $scope === [] || in_array((string) $workspace->getId(), $scope, true);
    }

    /** @return array<string,mixed> */
    public function read(UserEntity $user, string $id): array
    {
        $this->reader($user);
        $row = $this->store->get($id, self::SCOPE);
        if ($row['kind'] !== self::KIND) { throw new MissionException('agent_definition_not_found', 404); }

        return $this->present($row);
    }

    /**
     * Après la publication d'un profil de modèle, ses Agents actifs le reprennent : sans cela chacun
     * refusait de travailler (agent_republication_required) et ses routines s'arrêtaient jusqu'à ce
     * qu'un admin le réenregistre à la main (recette t07, 30/09). Un Agent refusé reste à republier.
     *
     * @return array{republished: list<string>, failed: array<string,string>}
     */
    public function republishModel(UserEntity $user, string $model, string $key): array
    {
        $this->administrator($user);
        $result = ['republished' => [], 'failed' => []];
        foreach ($this->store->all(self::KIND, self::SCOPE) as $row) {
            if ($row['status'] !== 'active' || ($row['payload']['model'] ?? null) !== $model) { continue; }
            $agent = $this->present($row);
            try { $this->save($user, $agent, $key . ':' . $row['id'], $row['id']); $result['republished'][] = (string) $agent['name']; }
            catch (MissionException $error) { $result['failed'][(string) $agent['name']] = $error->reason; }
        }
        return $result;
    }

    /** @return array<string,mixed> */
    public function save(UserEntity $user, array $input, string $key, ?string $id = null): array
    {
        $this->administrator($user);
        // An Agent a workspace owns stays its own when an administrator repairs it.
        $before = $id !== null ? $this->store->get($id, self::SCOPE)['payload'] : [];
        $home = $before[self::HOME] ?? null;

        return $this->keep($user, $input, $key, $id, is_string($home) ? $home : null,
            array_intersect_key($before, array_flip(['template_id', 'own_instructions'])));
    }

    /**
     * The Agents the owner of a shared workspace made (11/11). They are kept beside the platform's
     * own, tied to that one workspace: nobody else is offered them, and they go with it.
     *
     * @return list<array<string,mixed>>
     */
    public function ownedBy(UserEntity $user, WorkspaceEntity $workspace): array
    {
        $home = $this->home($user, $workspace);
        $rows = array_filter(
            iterator_to_array($this->store->all(self::KIND, self::SCOPE), false),
            static fn (array $row): bool => ($row['payload'][self::HOME] ?? null) === $home,
        );

        return array_map($this->present(...), array_values($rows));
    }

    /** @return array<string,mixed> */
    public function saveForWorkspace(UserEntity $user, WorkspaceEntity $workspace, array $input, string $key, ?string $id = null): array
    {
        $home = $this->home($user, $workspace);
        $current = null;
        if ($id !== null) {
            // Its starting model is the one it was made from: it does not change afterwards.
            $current = $this->owned($id, $home)['payload'];
            $modelId = (string) ($current['template_id'] ?? '');
        } else {
            $cap = self::cap($workspace);
            if ($cap !== null && count($this->ownedBy($user, $workspace)) >= $cap) {
                throw new MissionException('agent_cap_reached', 403);
            }
            $modelId = (string) ($input['template_id'] ?? '');
        }
        // Made from scratch (14/11, Yves: « l'admin ne peut pas créer tous les cas d'usage »): the owner chooses,
        // the engine is the platform's base for the model picked, among those of the plan.
        // A starting model is now copied into the sheet (14/11, step 3): the copy is the owner's, like one made
        // from scratch, and keeps the engine of what it was copied from.
        if ($modelId === '') {
            $copy = $current === null ? trim((string) ($input['copy_of'] ?? '')) : (string) ($current['copied_from'] ?? '');

            return $this->keep($user, $this->fromScratch($workspace, $input, $current, $copy), $key, $id, $home,
                ['template_id' => '', 'own_instructions' => trim((string) ($input['instructions'] ?? '')), 'copied_from' => $copy]);
        }
        $model = $this->startingModel($modelId);
        // The owner writes on top of the model's own instructions, never in their place.
        $own = trim((string) ($input['instructions'] ?? ''));
        if (mb_strlen($own) > 8000) { throw new MissionException('invalid_agent_definition', 422); }
        $composed = array_intersect_key($input, array_flip(['name', 'usage', 'avoid', 'description', 'role', 'avatar', 'revision']))
            + array_intersect_key($model, array_flip(self::FROM_MODEL)) + [
                'instructions' => trim($model['instructions'] . "\n\n" . $own),
                'tools' => self::chosenActions($model['tools'] ?? null, $input['tools'] ?? null),
                'status' => $input['status'] ?? true,
            ];
        $composed['automation'] = self::ownedAutomation($model, $input['automation'] ?? null);

        return $this->keep($user, $composed, $key, $id, $home, ['template_id' => $modelId, 'own_instructions' => $own]);
    }

    /**
     * What an owner's own Agent is made of when no model is picked: their choices, on the platform's base
     * (environment and resources of the engine of the model chosen). Nothing comes from an administrator's Agent.
     *
     * @return array<string,mixed>
     */
    private function fromScratch(WorkspaceEntity $workspace, array $input, ?array $current = null, string $copy = ''): array
    {
        $model = (string) ($input['model'] ?? '');
        if ($model === '' || ($this->models !== null && !$this->models->isAccessible($workspace, $model, offStillRuns: true))) {
            throw new MissionException('agent_model_not_available', 422);
        }
        $provider = $this->providerOf($model);
        // Its engine: that of the model it was copied from (skills and helpers included), as long as the engine stays
        // the same; otherwise the platform's base, so that what is added there reaches it at its next change.
        $source = $copy !== '' && $current === null ? $this->startingModel($copy) : null;
        $platform = $this->clientBase()[$provider] ?? null;
        $isFromBase = $copy === '' && !empty($platform['environment']);
        $base = match (true) {
            !$isFromBase && $current !== null && ($current['provider'] ?? null) === $provider => [
                'environment' => $current['environment'], 'resources' => $current['resources'] ?? [],
            ],
            $source !== null && ($source['provider'] ?? null) === $provider => ['environment' => $source['environment'], 'resources' => $source['resources'] ?? []],
            default => empty($platform['environment']) ? null : $this->composition->suited($model, $platform),
        };
        if (!is_array($base) || !is_string($base['environment'] ?? null) || $base['environment'] === '') {
            throw new MissionException('agent_base_required', 422);
        }
        $own = trim((string) ($input['instructions'] ?? ''));
        if ($own === '' || mb_strlen($own) > 20000) { throw new MissionException('invalid_agent_definition', 422); }
        $alone = is_array($input['automation'] ?? null) && filter_var($input['automation']['enabled'] ?? false, FILTER_VALIDATE_BOOL);
        if ($alone && (!is_numeric($input['automation']['max_credits'] ?? null) || (float) $input['automation']['max_credits'] <= 0)) {
            throw new MissionException('agent_budget_required', 422);
        }
        // Theirs to set, checked like an administrator's (normalize); the engine is never theirs.
        $chosen = array_diff_key($input, array_flip(['provider', 'resources', 'environment', 'template_id', 'copy_of', 'copied_from', 'workspace_ids', 'client_template', 'execution_profile', self::HOME]));
        // 15/11 (Yves, after the bench of « la porte Portia »): nothing to tick. The Agent has every action of its model
        // (no list = all) and every gesture; its « Access in Portia » and the work's mode decide what needs approval.
        unset($chosen['tools']);
        $chosen['gestures'] = MissionGestures::NAMES;
        $chosen['gestures_ask'] = [];

        return ['provider' => $provider, 'model' => $model, 'instructions' => $own,
            'environment' => $base['environment'], 'resources' => array_values((array) $base['resources'])] + $chosen;
    }

    /**
     * What an owner may build an Agent on (14/11, step 2): the models of the plan whose engine has a base,
     * each with the actions it would offer. Nothing of the engine itself.
     *
     * @return list<array{id:string,label:string,tools:list<array{name:string,label:string,description:string}>}>
     */
    public function scratchModels(WorkspaceEntity $workspace): array
    {
        $base = $this->clientBase();
        $models = [];
        foreach ($this->store->all('runtime_profile', self::SCOPE) as $published) {
            $model = (string) ($published['payload']['model'] ?? '');
            $engine = $base[Provider::profile($published['payload']['profile'] ?? [])] ?? null;
            if ($published['status'] !== 'published' || $model === '' || !is_string($engine['environment'] ?? null) || isset($models[$model])) { continue; }
            if ($this->models !== null && !$this->models->isAccessible($workspace, $model, offStillRuns: true)) { continue; }
            try {
                $engine = $this->composition->suited($model, $engine);
                $profile = $this->composition->compileAdministrative(
                    $model,
                    $engine['resources'],
                    $engine['environment'],
                );
            } catch (MissionException) {
                continue;
            }
            $tools = [];
            foreach ($profile['tools'] ?? [] as $name => $tool) {
                $tools[] = ['name' => (string) $name, 'label' => (string) ($tool['label'] ?? $name), 'description' => (string) ($tool['description'] ?? '')];
            }
            $models[$model] = ['id' => $model, 'label' => (string) ($published['payload']['profile']['label'] ?? $published['payload']['label'] ?? $model), 'tools' => $tools];
        }

        // Two models under one name (« Claude Sonnet 5 » for 5 and 5.5 on the recette): the id tells them apart, as in #315.
        $names = array_count_values(array_column($models, 'label'));
        foreach ($models as &$entry) {
            if ($names[$entry['label']] > 1) { $entry['label'] .= ' (' . $entry['id'] . ')'; }
        }
        unset($entry);

        return array_values($models);
    }

    /** @return array<string,array{environment?:string,resources?:list<string>}> the base per engine, set by an administrator */
    public function clientBase(): array
    {
        return (array) ($this->store->byKey('runtime_setting', self::SCOPE, 'client_base')['payload']['value'] ?? []);
    }

    /** The engine of a model ready for Agents: the one its published profile names. */
    private function providerOf(string $model): string
    {
        foreach ($this->store->all('runtime_profile', self::SCOPE) as $profile) {
            if ($profile['status'] === 'published' && ($profile['payload']['model'] ?? null) === $model) {
                return Provider::profile($profile['payload']['profile'] ?? []);
            }
        }
        throw new MissionException('agent_model_not_available', 422);
    }

    /**
     * The starting models an owner picks from (11/11): the platform's active Agents an administrator
     * marked so. Only what the owner needs to choose: no engine, no resource, no instruction.
     *
     * @return list<array{id:string,name:string,description:string,usage:string,role:string,avatar:mixed,tools:null|list<string>,automation:bool}>
     */
    public function startingModels(): array
    {
        $models = [];
        foreach ($this->store->all(self::KIND, self::SCOPE) as $row) {
            $payload = $row['payload'];
            if ($row['status'] !== 'active' || ($payload['client_template'] ?? false) !== true || isset($payload[self::HOME])) { continue; }
            $models[] = [
                'id' => $row['id'], 'name' => (string) $payload['name'], 'description' => (string) ($payload['description'] ?? ''),
                'usage' => (string) ($payload['usage'] ?? ''), 'role' => (string) ($payload['role'] ?? ''), 'avatar' => $payload['avatar'] ?? null,
                'tools' => $payload['tools'] ?? array_keys($payload['execution_profile']['profile']['tools'] ?? []),
                'automation' => self::automation($payload)['enabled'],
            ];
        }

        return $models;
    }

    /**
     * A starting model as the owner's sheet receives it to copy (14/11, step 3): what it says and what it may do,
     * its instructions included, which become the owner's to change. Nothing of its engine.
     *
     * @return array<string,mixed>
     */
    public function copyOf(string $id): array
    {
        $model = $this->startingModel($id);
        $alone = self::automation($model);

        return [
            'name' => (string) $model['name'], 'role' => (string) ($model['role'] ?? ''), 'usage' => (string) ($model['usage'] ?? ''),
            'instructions' => (string) $model['instructions'], 'model' => (string) $model['model'], 'tools' => $model['tools'] ?? null,
            'gestures' => $model['gestures'] ?? [], 'gestures_ask' => $model['gestures_ask'] ?? [],
            'connectors' => $model['connectors'] ?? [], 'connector_actions' => (object) ($model['connector_actions'] ?? []),
            'portia_access' => $model['portia_access'] ?? null, 'mcp' => self::acceptsMcp($model), 'run_budget' => $model['run_budget'] ?? null,
            'automation' => $alone['enabled'], 'max_credits' => $alone['max_credits'],
        ];
    }

    /** Whether this person may make one more Agent here: the owner, a starting model, room in the plan. */
    public function mayMake(UserEntity $user, WorkspaceEntity $workspace): bool
    {
        try {
            $made = count($this->ownedBy($user, $workspace));
        } catch (MissionException) {
            return false;
        }
        $cap = self::cap($workspace);

        // A starting model, or the base an Agent made from scratch runs on (14/11).
        return ($cap === null || $made < $cap) && ($this->startingModels() !== [] || $this->clientBase() !== []);
    }

    /**
     * Throws what would stop one of these Agents, before the first is made (28/12): a process makes all of its own,
     * or none.
     *
     * @param list<array<string,mixed>> $sheets
     */
    public function assertMakeable(UserEntity $user, WorkspaceEntity $workspace, array $sheets): void
    {
        $made = count($this->ownedBy($user, $workspace));
        $cap = self::cap($workspace);
        if ($cap !== null && $made + count($sheets) > $cap) {
            throw new MissionException('agent_cap_reached', 403);
        }
        foreach ($sheets as $sheet) {
            $this->assertAvailableComposition($this->definition($this->fromScratch($workspace, $sheet)));
        }
    }

    /** How many Agents the plan of a workspace lets its owner make: null = no limit, 0 without a plan. */
    public static function cap(WorkspaceEntity $workspace): ?int
    {
        $config = $workspace->getSubscription()?->getPlan()->getConfig();

        return $config === null ? 0 : $config->ownedAgents;
    }

    private function startingModel(string $id): array
    {
        try { $row = $id !== '' ? $this->store->get($id, self::SCOPE) : null; }
        catch (\Throwable) { $row = null; }
        if ($row === null || $row['kind'] !== self::KIND || $row['status'] !== 'active'
            || ($row['payload']['client_template'] ?? false) !== true || isset($row['payload'][self::HOME])) {
            throw new MissionException('agent_template_not_found', 404);
        }

        return $row['payload'];
    }

    /** The actions the owner keeps: a part of the model's, never one more. */
    private static function chosenActions(?array $offered, mixed $asked): ?array
    {
        if ($asked === null) { return $offered; }
        if (!is_array($asked) || ($offered !== null && array_diff($asked, $offered))) {
            throw new MissionException('agent_tool_unavailable', 422);
        }

        return array_values($asked);
    }

    /**
     * Working alone (routines, processes): only when the model allows it, and always under a budget
     * per run, at most the model's own.
     */
    private static function ownedAutomation(array $model, mixed $asked): array
    {
        $allowed = self::automation($model);
        if (!$allowed['enabled'] || !is_array($asked) || !filter_var($asked['enabled'] ?? false, FILTER_VALIDATE_BOOL)) {
            // Said in full: left unsaid, an Agent that may « decide alone » would work unattended without a cap.
            return ['enabled' => false, 'max_credits' => null, 'hourly' => false];
        }
        $max = $asked['max_credits'] ?? null;
        if (!is_numeric($max) || (float) $max <= 0) { throw new MissionException('agent_budget_required', 422); }
        $ceiling = $allowed['max_credits'] ?? null;

        return ['enabled' => true, 'max_credits' => $ceiling !== null ? min((float) $max, (float) $ceiling) : (float) $max, 'hourly' => $allowed['hourly'] ?? false];
    }

    /** @return array{deleted: true, missions: int, routines: int} */
    public function deleteForWorkspace(UserEntity $user, WorkspaceEntity $workspace, string $id, bool $history): array
    {
        $this->owned($id, $this->home($user, $workspace));

        return $this->erase($id, $history);
    }

    /** A workspace is removed: the Agents it owned go with it, their routines too. */
    public function deleteAllOf(string $workspaceId): int
    {
        $removed = 0;
        foreach (iterator_to_array($this->store->all(self::KIND, self::SCOPE), false) as $row) {
            if (($row['payload'][self::HOME] ?? null) !== $workspaceId) { continue; }
            $this->erase($row['id'], false);
            ++$removed;
        }

        return $removed;
    }

    /** Only the owner of a shared workspace makes Agents for it; a personal one has none. */
    private function home(UserEntity $user, WorkspaceEntity $workspace): string
    {
        if (!$workspace->isShared() || !$workspace->getOwner()->getId()->equals($user->getId())) {
            throw new MissionException('workspace_owner_required', 403);
        }

        return (string) $workspace->getId();
    }

    private function owned(string $id, string $home): array
    {
        $row = $this->store->get($id, self::SCOPE);
        if ($row['kind'] !== self::KIND || ($row['payload'][self::HOME] ?? null) !== $home) {
            throw new MissionException('agent_definition_not_found', 404);
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private function keep(UserEntity $user, array $input, string $key, ?string $id, ?string $home, array $made = []): array
    {
        $payload = $this->definition($input);
        if ($home !== null) {
            // Never read from the form: where it lives is decided here, and an Agent of a workspace
            // is never itself a starting model.
            $payload['workspace_ids'] = [$home];
            $payload[self::HOME] = $home;
            unset($payload['client_template']);
            $payload += $made;
        }
        if ($payload['status']) {
            $this->assertAvailableComposition($payload);
            $profile = self::withOutcome($this->composition->compileAdministrative($payload['model'], $payload['resources'], $payload['environment']), $payload);
            // Les actions sont celles que le modèle publie : l'Agent en choisit
            // une partie, il n'en invente pas.
            if (array_diff($payload['tools'] ?? [], array_keys($profile['tools'] ?? []))) { throw new MissionException('agent_tool_unavailable', 422); }
            $payload['execution_profile'] = ['model' => $payload['model'], 'profile' => $profile,
                'combination_fingerprint' => \AgentWork\Infrastructure\RuntimeProfile::combination($payload['model'], $profile),
                'components_fingerprint' => MissionStore::fingerprint($profile)];
            // Skills or collaborators beyond the model's qualified profile: the engine must
            // accept this exact composition, unless the Agent already ran with it.
            $previous = $id !== null ? ($this->store->get($id, self::SCOPE)['payload']['execution_profile']['combination_fingerprint'] ?? null) : null;
            if (isset($profile['qualification']['composed_from']) && $previous !== $payload['execution_profile']['combination_fingerprint']) {
                if (!$this->engines) { throw new MissionException('provider_adapter_unavailable', 503); }
                try { $this->engines->providerAccepts($payload['model'], $profile, 'agent-' . $key); }
                catch (MissionException $e) { throw new MissionException('agent_composition_refused', 422, $e->detail ?? $e->reason); }
            }
        }

        if ($id === null) {
            $row = $this->store->create(self::KIND, self::SCOPE, (string) $user->getId(), $user->getId() . ':' . $key, $payload, status: $payload['status'] ? 'active' : 'inactive');
            // Compared as kept: a whole budget (200.0) comes back from the store as 200, and an Agent made
            // with a routine budget at once was refused as « another request ».
            if ($row['payload'] !== json_decode((string) json_encode($payload), true)) { throw new MissionException('idempotency_payload_mismatch', 409); }
        } else {
            $row = $this->store->get($id, self::SCOPE);
            if ($row['kind'] !== self::KIND) { throw new MissionException('agent_definition_not_found', 404); }
            if (!isset($input['revision']) || (int) $input['revision'] !== $row['revision']) { throw new MissionException('agent_definition_changed', 409); }
            $row['payload'] = $payload;
            $row['status'] = $payload['status'] ? 'active' : 'inactive';
            $row = $this->store->save($row);
        }

        return $this->present($row);
    }

    /**
     * Deletes an Agent for good (26/09). Its routines are deleted and their
     * mandates revoked, as the routine's own "Supprimer" does; its tests go.
     * With $history its jobs are erased like "Effacer ce travail": cancelled,
     * then their provider sessions, agents, environments and vaults deleted,
     * then their traces, leaving an accounting skeleton.
     *
     * @return array{deleted: true, missions: int, routines: int}
     */
    public function delete(UserEntity $user, string $id, bool $history): array
    {
        $this->administrator($user);
        $row = $this->store->get($id, self::SCOPE);
        if ($row['kind'] !== self::KIND) { throw new MissionException('agent_definition_not_found', 404); }

        return $this->erase($id, $history);
    }

    /** @return array{deleted: true, missions: int, routines: int} */
    private function erase(string $id, bool $history): array
    {
        return $this->store->transaction(function () use ($id, $history) {
            $routines = 0;
            foreach ($this->store->referencing('trigger', $id) as $trigger) {
                if ($trigger['status'] === 'deleted') { continue; }
                if (!empty($trigger['payload']['mandate_id'])) {
                    $mandate = $this->store->get((string) $trigger['payload']['mandate_id'], $trigger['workspace_id']);
                    if ($mandate['status'] === 'active') { $mandate['status'] = 'revoked'; $this->store->save($mandate); }
                }
                $trigger['status'] = 'deleted'; $this->store->save($trigger); ++$routines;
            }
            foreach ($this->store->referencing('routine_template', $id) as $template) { $template['status'] = 'deleted'; $this->store->save($template); }
            foreach ($this->store->referencing('agent_test', $id) as $test) { $this->store->delete($test['id']); }
            $missions = 0;
            if ($history) {
                foreach ($this->store->referencing('mission', $id, 5000) as $mission) {
                    if (($mission['payload']['configuration']['agent_definition_id'] ?? null) !== $id || !empty($mission['payload']['delete_requested'])) { continue; }
                    $mission['payload']['cancel_requested'] = true;
                    $mission['payload']['delete_requested'] = true;
                    $this->store->save($mission);
                    $cleanup = $this->store->create('cleanup', $mission['workspace_id'], $mission['owner_id'], $mission['id'], [], $mission['id']);
                    $cleanup['next_at'] = 0; $this->store->save($cleanup);
                    ++$missions;
                }
            }
            $this->store->delete($id);

            return ['deleted' => true, 'missions' => $missions, 'routines' => $routines];
        });
    }

    /** A mission reads this immutable snapshot, never the mutable agent form. */
    public function resolveForMission(string $id, ?WorkspaceEntity $workspace = null, ?UserEntity $user = null): array
    {
        $row = $this->store->get($id, self::SCOPE);
        if ($row['kind'] !== self::KIND || $row['status'] !== 'active') { throw new MissionException('agent_not_available', 404); }
        $definition = $row['payload'];
        if ($workspace !== null && !self::opensTo($definition, $workspace)) { throw new MissionException('agent_not_available', 404); }
        if ($workspace !== null && $user !== null && !$this->audience()->allows($workspace, $user, $id)) {
            throw new MissionException('agent_not_open_to_you', 403);
        }
        $snapshot = $definition['execution_profile'] ?? null;
        if (!is_array($snapshot) || !is_array($snapshot['profile'] ?? null)
            || ($snapshot['model'] ?? null) !== ($definition['model'] ?? null)
            || ($snapshot['combination_fingerprint'] ?? '') !== \AgentWork\Infrastructure\RuntimeProfile::combination((string) $snapshot['model'], $snapshot['profile'])) {
            throw new MissionException('agent_republication_required', 409);
        }
        if ($workspace !== null && $this->models !== null && !$this->models->isAccessible($workspace, (string) $definition['model'], offStillRuns: true)) {
            throw new MissionException('model_not_in_plan', 403);
        }

        // Une définition publiée conserve des références immuables. On les
        // relit néanmoins avant chaque mission : une ressource retirée ne doit
        // pas rester sélectionnable parce qu'un ancien navigateur la connaît.
        try {
            $current = self::withOutcome($this->composition->compileAdministrative((string) $definition['model'], $definition['resources'] ?? [], $definition['environment'] ?? null), $definition);
        } catch (MissionException $error) {
            throw new MissionException($error->reason, $error->httpStatus, $error->detail);
        }
        if (RuntimeProfile::combination((string) $definition['model'], $current)
            !== RuntimeProfile::combination((string) $snapshot['model'], $snapshot['profile'])) {
            throw new MissionException('agent_republication_required', 409);
        }

        return ['id' => $row['id'], 'revision' => $row['revision'], 'definition' => $definition, 'execution_profile' => $snapshot];
    }

    public static function acceptsMcp(array $definition): bool
    {
        return ($definition['mcp']['accepts'] ?? false) === true;
    }

    /** @return array{name:string,usage:string,description:string,provider:string,model:string,instructions:string,resources:list<string>,environment:?string,tools:?list<string>,modes:list<string>,default_mode:string,workspace_ids:list<string>,status:bool} */
    private function definition(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $usage = trim((string) ($input['usage'] ?? ''));
        // What it must not be handed (28/09, t10): the chat reads it with « usage » to choose.
        $avoid = trim((string) ($input['avoid'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        $role = trim((string) ($input['role'] ?? ''));
        // Une adresse déjà stockée par l'API d'administration (AssistantAvatarService).
        $avatar = $input['avatar'] ?? null;
        if (mb_strlen($role) > 40 || mb_strlen($avoid) > 500 || ($avatar !== null && (!is_string($avatar) || strlen($avatar) > 500 || !preg_match('#^https?://#i', $avatar)))) {
            throw new MissionException('invalid_agent_definition', 422);
        }
        // Sans liste, l'Agent garde toutes les actions de son modèle, comme
        // avant l'existence de ce choix.
        $tools = $input['tools'] ?? null;
        $modes = $input['modes'] ?? AuthorizationMode::OFFERED;
        $scope = $input['workspace_ids'] ?? [];
        // Les connecteurs Composio que cet Agent peut utiliser dans une routine (Gmail, Agenda…).
        $connectors = $input['connectors'] ?? [];
        $automation = $input['automation'] ?? null;
        if ($automation !== null) {
            $max = $automation['max_credits'] ?? null;
            if (!is_array($automation) || ($max !== null && $max !== '' && (!is_numeric($max) || (float) $max <= 0 || (float) $max > 1000000))) {
                throw new MissionException('invalid_agent_definition', 422);
            }
            $automation = ['enabled' => filter_var($automation['enabled'] ?? false, FILTER_VALIDATE_BOOL), 'max_credits' => $max === null || $max === '' ? null : (float) $max,
                'hourly' => filter_var($automation['hourly'] ?? false, FILTER_VALIDATE_BOOL)];
        }
        $strings = static fn ($list, int $max, int $length): bool => is_array($list) && array_is_list($list) && count($list) <= $max
            && !array_filter($list, static fn ($value) => !is_string($value) || trim($value) === '' || strlen($value) > $length);
        if (mb_strlen($description) > 500 || ($tools !== null && !$strings($tools, 100, 120)) || !$strings($scope, 500, 64) || !$strings($connectors, 50, 64)
            || !$strings($modes, 4, 20) || $modes === [] || array_diff($modes, AuthorizationMode::OFFERED)) {
            throw new MissionException('invalid_agent_definition', 422);
        }
        $modes = array_values(array_intersect(AuthorizationMode::OFFERED, $modes));
        $defaultMode = (string) ($input['default_mode'] ?? (in_array(AuthorizationMode::DEFAULT, $modes, true) ? AuthorizationMode::DEFAULT : $modes[0]));
        if (!in_array($defaultMode, $modes, true)) { throw new MissionException('invalid_agent_definition', 422); }
        $provider = (string) ($input['provider'] ?? '');
        $model = trim((string) ($input['model'] ?? ''));
        $instructions = trim((string) ($input['instructions'] ?? ''));
        $resources = $input['resources'] ?? [];
        $environment = $input['environment'] ?? null;

        if ($name === '' || mb_strlen($name) > 120 || mb_strlen($usage) > 500 || !in_array($provider, [Provider::OPENAI, Provider::ANTHROPIC], true)
            || $model === '' || mb_strlen($model) > 200 || $instructions === '' || mb_strlen($instructions) > 32000
            || !is_array($resources) || !array_is_list($resources) || count($resources) > 250
            || array_filter($resources, static fn ($value) => !is_string($value) || trim($value) === '' || strlen($value) > 240)
            || ($environment !== null && (!is_string($environment) || trim($environment) === '' || strlen($environment) > 240))) {
            throw new MissionException('invalid_agent_definition', 422);
        }

        $resources = array_values(array_unique(array_map('trim', $resources)));
        if ($environment !== null) { $environment = trim($environment); }

        return [
            'name' => $name,
            'usage' => $usage,
            'avoid' => $avoid,
            'provider' => $provider,
            'model' => $model,
            'instructions' => $instructions,
            'description' => $description,
            'role' => $role,
            'avatar' => $avatar,
            'resources' => $resources,
            'environment' => $environment,
            'tools' => $tools === null ? null : array_values(array_unique(array_map('trim', $tools))),
            'modes' => $modes,
            'default_mode' => $defaultMode,
            'asks_budget' => filter_var($input['asks_budget'] ?? false, FILTER_VALIDATE_BOOL),
            'workspace_ids' => array_values(array_unique(array_map('trim', $scope))),
            'connectors' => array_values(array_unique(array_map(static fn ($slug) => strtolower(trim($slug)), $connectors))),
        ] + ($automation !== null ? ['automation' => $automation] : [])
            // Accepts the MCP connections of the workspace it runs in. A platform
            // Agent never names one: they are resolved at launch, per workspace.
            + (isset($input['mcp']) ? ['mcp' => ['accepts' => is_array($input['mcp']) && filter_var($input['mcp']['accepts'] ?? false, FILTER_VALIDATE_BOOL)]] : [])
            + (($outcome = self::outcome($input['outcome'] ?? null, $provider)) !== null ? ['outcome' => $outcome] : [])
            + (($hosts = self::allowedHosts($input['allowed_hosts'] ?? [], $provider)) !== []
                ? ['allowed_hosts' => $hosts] : [])
            // What it may open and change inside Portia (trou n°10); absent, everything stays open.
            + (is_array($input['portia_access'] ?? null)
                ? ['portia_access' => (new PortiaAccess($input['portia_access']))->toArray()] : [])
            // The gestures it may make in a work's folder, ticked one by one; absent, none (Yves 14/11).
            + (is_array($input['gestures'] ?? null)
                ? ['gestures' => array_values(array_intersect(MissionGestures::NAMES, $input['gestures']))] : [])
            // Those it makes only with the person's approval (lot 4, 14/11), among the ticked ones.
            + (is_array($input['gestures_ask'] ?? null) && is_array($input['gestures'] ?? null)
                ? ['gestures_ask' => array_values(array_intersect(MissionGestures::NAMES, $input['gestures'], $input['gestures_ask']))] : [])
            // The actions of each connector it gets, ticked on its sheet (14/11: Outlook's twenty actions were half of the
            // context every work re-sends, calendar and sending included for an Agent that only drafts); absent, all.
            + (is_array($input['connector_actions'] ?? null)
                ? ['connector_actions' => self::connectorActions($input['connector_actions'], $connectors)] : [])
            // The credits one run may spend, all its wake-ups included (lot 4); absent, the default.
            + (is_numeric($input['run_budget'] ?? null) && (float) $input['run_budget'] > 0
                ? ['run_budget' => min(1000000.0, (float) $input['run_budget'])] : [])
            // A starting model for the Agents the owners of workspaces make (11/11).
            + (filter_var($input['client_template'] ?? false, FILTER_VALIDATE_BOOL) ? ['client_template' => true] : []) + [
            'status' => filter_var($input['status'] ?? true, FILTER_VALIDATE_BOOL),
        ];
    }

    /**
     * The final grid a Claude Agent's work must pass before it ends (t14, 28/09): Claude
     * grades the result against it and goes back to work, up to max_iterations times.
     * It was reachable only through a model's shared profile, i.e. for every Agent at once.
     *
     * @return null|array{rubric: string, max_iterations: int}
     */
    /** The Agent's own final grid joins its compiled profile, at save and at each launch alike. */
    private static function withOutcome(array $profile, array $definition): array
    {
        if (isset($definition['outcome'])) { $profile['anthropic']['outcome'] = $definition['outcome']; }
        // Closes the Agent's sandbox and web tools to its own sites (Profile::networking).
        if (!empty($definition['allowed_hosts'])) {
            $profile['environment']['config']['networking'] = ['type' => 'limited', 'allowed_hosts' => $definition['allowed_hosts'], 'allow_mcp_servers' => true];
        }
        return $profile;
    }

    /** Hostnames as Anthropic reads them: `example.com` or `*.example.com`, no scheme, port or path. */
    private static function allowedHosts(mixed $hosts, string $provider): array
    {
        if (is_string($hosts)) { $hosts = preg_split('/[\s,]+/', $hosts, -1, PREG_SPLIT_NO_EMPTY); }
        if (!is_array($hosts) || count($hosts) > 200) { throw new MissionException('invalid_allowed_hosts', 422); }
        $hosts = array_values(array_unique(array_map(static fn ($host) => strtolower(trim((string) $host)), $hosts)));
        $hosts = array_values(array_filter($hosts, static fn ($host) => $host !== ''));
        foreach ($hosts as $host) {
            if (!preg_match('/^(\*\.)?([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z][a-z0-9-]{0,62}$/D', $host)) { throw new MissionException('invalid_allowed_hosts', 422, $host); }
        }
        if ($hosts !== [] && $provider !== Provider::ANTHROPIC) { throw new MissionException('invalid_allowed_hosts', 422); }
        return $hosts;
    }

    private static function outcome(mixed $outcome, string $provider): ?array
    {
        if (!is_array($outcome) || trim((string) ($outcome['rubric'] ?? '')) === '') { return null; }
        $rubric = trim((string) $outcome['rubric']);
        $iterations = (int) ($outcome['max_iterations'] ?? 3);
        if ($provider !== Provider::ANTHROPIC || mb_strlen($rubric) > 20000 || $iterations < 1 || $iterations > 20) {
            throw new MissionException('invalid_agent_definition', 422);
        }
        return ['rubric' => $rubric, 'max_iterations' => $iterations];
    }

    /**
     * The editor is only a composition of resources already prepared by the
     * administrator.  Validate the same catalogue on the server so a stale
     * browser cannot activate an agent with a removed model or resource.
     */
    private function assertAvailableComposition(array $definition): void
    {
        // An inactive draft keeps its last choices so an administrator can
        // repair it after a model or connection becomes available again.
        if (!$definition['status']) { return; }

        $published = null;
        foreach ($this->store->all('runtime_profile', self::SCOPE) as $profile) {
            if ($profile['status'] !== 'published' || ($profile['payload']['model'] ?? null) !== $definition['model']) { continue; }
            if (Provider::profile($profile['payload']['profile'] ?? []) !== $definition['provider']) { continue; }
            $published = $profile;
            break;
        }
        if (!$published) { throw new MissionException('agent_model_not_available', 422); }

        $catalogue = $this->composition->resources();
        $compatible = static fn (?array $resource): bool => $resource !== null
            && $resource['provider'] === $definition['provider']
            && ($resource['models'] === [] || in_array($definition['model'], $resource['models'], true));

        $references = array_values(array_unique($definition['resources']));
        foreach ($references as $reference) {
            if (!$compatible($catalogue[$reference] ?? null)) { throw new MissionException('agent_resource_unavailable:' . $reference, 422); }
        }
        if (!$definition['environment'] || !$compatible($catalogue[$definition['environment']] ?? null)
            || ($catalogue[$definition['environment']]['kind'] ?? null) !== 'environment') {
            throw new MissionException('agent_environment_required', 422);
        }
    }

    /** @return array<string,mixed> */
    private function present(array $row): array
    {
        return array_merge([
            'id' => $row['id'],
            'revision' => $row['revision'],
            'created_at' => date(DATE_ATOM, $row['created_at']),
            'updated_at' => date(DATE_ATOM, $row['updated_at']),
        ], $row['payload'], ['status' => $row['status'] === 'active' ? 1 : 0]);
    }

    public function audience(): AgentAudience
    {
        return $this->audience ??= new AgentAudience($this->store, $this->folders, $this->folderAccess);
    }

    /** Changing needs admin.agents.manage (admin roles, lot 4). */
    private function administrator(UserEntity $user): void
    {
        if (!$this->audience()->administrator($user)) {
            throw new MissionException('platform_administrator_required', 403);
        }
    }

    /** Reading needs admin.agents.view (admin roles, lot 4). */
    private function reader(UserEntity $user): void
    {
        if (!$this->audience()->reader($user)) {
            throw new MissionException('platform_administrator_required', 403);
        }
    }

}
