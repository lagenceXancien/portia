<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\Anthropic;
use AgentWork\Application\{AgentGuide, MissionContext, MissionGatewayToken, MissionInputs, MissionTools};
use AgentWork\Application\MissionToolRegistryInterface;
use AgentWork\Domain\{AuthorizationMode, MissionException};
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Infrastructure\Services\PersonalizationBuilder;
final class SessionConfiguration
{
    private MissionContext $context;

    public function __construct(
        private RuntimeProfile $runtime,
        private Resources $resources,
        private ManagedAgentsClient $client,
        private MissionGatewayToken $tokens,
        private MissionInputs $inputs,
        #[\Easy\Container\Attributes\Inject(MissionTools::class)] private MissionToolRegistryInterface $tools,
        private ?\AgentWork\Application\AgentMemories $memories = null,
        private ?Connections $connections = null,
        private ?WorkerBridge $worker = null,
        ?MissionContext $context = null,
    ) {
        $this->context = $context ?? new MissionContext($inputs);
    }

    public function build(array $mission): array
    {
        $c = $mission['payload']['configuration']; $p = $c['profile']; Profile::validate($p);
        $options = $p['anthropic'] ?? [];
        // Sans passerelle MCP publique, les actions Avatawork sont des outils
        // « custom » : Claude les demande, le runner les exécute et répond, comme
        // les fonctions OpenAI. Rien à exposer sur Internet, en local comme en préversion.
        $gateway = rtrim((string) $this->runtime->get('mcp_url', ''), '/');
        $url = $gateway === '' ? '' : $gateway . '/' . $mission['id'];
        $definitions = $this->tools->definitions($mission);
        $vaults = [];
        if ($definitions !== [] && $url !== '') {
            if (!str_starts_with($url, 'https://')) { throw new MissionException('https_mcp_url_required'); }
            $vault = $this->resources->ensure($mission, 'vault', '/vaults', [], 'gateway', 'display_name');
            $credential = $this->resources->ensure($mission, 'credential', '/vaults/' . $vault['id'] . '/credentials',
                ['auth' => ['type' => 'static_bearer', 'mcp_server_url' => $url, 'token' => $this->tokens->token($mission)]], 'gateway', 'display_name');
            $this->resources->registerGatewayVault($mission, $vault, $credential);
            $vaults[] = $vault['id'];
        }
        $external = $this->connections?->mcp($mission) ?? ['servers' => [], 'tools' => [], 'vaults' => []];
        if (!empty($c['mcp_connections']) && !$this->connections) { throw new MissionException('connection_service_unavailable'); }
        $vaults = [...$vaults, ...$external['vaults']];
        $told = AgentGuide::for($mission, $c['instructions'], array_column($definitions, 'name'));
        $skills = $options['skills'] ?? [];
        $agentBody = $this->agent($mission, $c['model'], $told, $skills, $definitions, $url, $external);
        $roster = [];
        foreach ($options['agents'] ?? [] as $i => $spec) {
            if ($spec['type'] === 'self') { $roster[] = ['type' => 'self']; continue; }
            if ($spec['type'] === 'advisor') {
                continue;
            }
            $allowed = array_values(array_filter($definitions, fn ($d) => in_array($d['name'], $spec['tools'] ?? [], true)));
            $told = AgentGuide::forSpecialist($mission, $spec['instructions'] ?? '', array_column($allowed, 'name'));
            $body = $this->agent(
                $mission,
                $spec['model'],
                $told,
                $spec['skills'] ?? [],
                $allowed,
                $url,
                $external,
                $spec['model_options'] ?? [],
            );
            // The coordinator picks a specialist from its description: its name and its job, never an internal id.
            $body['description'] = mb_substr(trim(($spec['name'] ?? 'Spécialiste') . ' : ' . ($spec['instructions'] ?? '')), 0, 500);
            $sub = $this->resources->ensure($mission, 'agent', '/agents', $body, 'specialist-' . $i);
            $roster[] = ['type' => 'agent', 'id' => $sub['id'], 'version' => $sub['version']];
        }
        $advisor = Profile::advisor($options['agents'] ?? [], $c['model']);
        $agentBody += self::team($roster, $advisor === null ? null : $this->resources->model($mission, $advisor));
        $agent = $this->resources->ensure($mission, 'agent', '/agents', $agentBody, 'coordinator');
        $environment = $p['environment'];
        $selfHosted = $environment['type'] === 'anthropic_self_hosted';
        if ($selfHosted) {
            $stats = $this->client->request('GET', '/environments/' . ManagedAgentsClient::id($environment['environment_id']) . '/work/stats');
            if (($stats['workers_polling'] ?? 0) < 1) { throw new MissionException('self_hosted_worker_offline'); }
        }
        if (isset($environment['environment_id'])) { $environmentId = ManagedAgentsClient::id($environment['environment_id']); }
        else {
            $config = ($environment['config'] ?? []) + ['type' => 'cloud', 'networking' => Profile::networking($p)];
            $environmentId = $this->resources->ensure($mission, 'environment', '/environments', ['config' => $config], 'sandbox')['id'];
        }
        $resources = $this->memories?->mounts($mission) ?? [];
        if (!empty($options['memory_refs']) && !$this->memories) { throw new MissionException('memory_service_unavailable'); }
        if ($selfHosted) {
            if (!$this->worker) {
                throw new MissionException('self_hosted_worker_bridge_unavailable');
            }
            foreach ([...($environment['files'] ?? []), ...$this->inputs->files($mission, true)] as $file) {
                $this->worker->stage($mission, $file);
            }
        }
        if (!$selfHosted) {
            $resources = [...$resources, ...$this->files($mission)];
        }

        return [
            'agent' => ['type' => 'agent', 'id' => $agent['id'], 'version' => $agent['version']],
            'environment_id' => $environmentId,
            'vault_ids' => $vaults,
            'resources' => $resources,
            'budget' => Profile::budget($mission),
            'metadata' => [
                'avatawork_mission' => $mission['id'],
                'avatawork_attempt' => $mission['payload']['attempt_id'],
                'avatawork_workspace' => $mission['workspace_id'],
            ],
        ];
    }

    /**
     * The team as the engine takes it since October 2026: the helpers it is given and those it makes up for one piece
     * of work, all working at the same time, and a stronger model to ask before a difficult choice.
     *
     * « Workflow runs » stay off: nothing we can send ends one (neither « Pause » nor « Stop » would hold), and none
     * waits for an approval. Twenty-five helpers at once are enough until they can be stopped.
     *
     * @param list<array<string,mixed>> $helpers
     * @return array{multiagent?:array<string,mixed>} nothing for an Agent that works alone
     */
    public static function team(array $helpers, ?string $advisor): array
    {
        if ($helpers === [] && $advisor === null) {
            return [];
        }

        return ['multiagent' => [
            'type' => 'multiagent_20261001',
            'subagents' => $helpers === []
                ? ['type' => 'disabled'] : ['type' => 'enabled', 'predefined_agents' => $helpers],
            'workflows' => ['type' => 'disabled'],
            'advisor' => $advisor === null ? ['type' => 'disabled'] : ['type' => 'enabled', 'model' => $advisor],
        ]];
    }

    /** What a session keeps from its opening to its end; null when it serves a single work. */
    public function signature(array $mission): ?string
    {
        $configuration = $mission['payload']['configuration'];
        $profile = $configuration['profile'];
        $environment = $profile['environment'] ?? [];
        // A gateway's address names the work, and our own machines keep the files of each work apart.
        if (
            (string) $this->runtime->get('mcp_url', '') !== ''
            || ($environment['type'] ?? '') === 'anthropic_self_hosted'
        ) {
            return null;
        }
        $options = $profile['anthropic'] ?? [];
        $definitions = $this->tools->definitions($mission);
        $connections = $this->connections?->identities($mission) ?? [];

        return MissionStore::fingerprint([
            $configuration['model'],
            $options['model_options'] ?? [],
            $options['skills'] ?? [],
            self::system(
                AgentGuide::for($mission, $configuration['instructions'], array_column($definitions, 'name')),
                array_column($connections, 1),
            ),
            $options['agents'] ?? [],
            // What a specialist may do is fixed when the session opens; a copy of the Agent takes the Agent's rights.
            in_array('specialist', array_column($options['agents'] ?? [], 'type'), true)
                ? [$mission['payload']['authorization_mode'] ?? '', $definitions] : [],
            $environment,
            Profile::networking($profile),
            $this->memories?->mounts($mission) ?? [],
            $connections,
        ]);
    }

    /** What a session takes in while it goes on: this work's actions and budget, then the documents it lacks. */
    public function update(array $mission): void
    {
        $this->allow($mission, ['budget' => Profile::budget($mission)]);
        $this->mount($mission);
    }

    /** The session's tools, as the work's mode allows them now. */
    public function allow(array $mission, array $more = []): void
    {
        $configuration = $mission['payload']['configuration'];
        $external = $this->connections?->mcp($mission) ?? ['servers' => [], 'tools' => []];
        $definitions = $this->tools->definitions($mission);
        $agent = $this->agent($mission, $configuration['model'], '', [], $definitions, '', $external);
        $this->client->request(
            'POST',
            '/sessions/' . ManagedAgentsClient::id($mission['payload']['session_id']),
            $more + ['agent' => ['tools' => $agent['tools'], 'mcp_servers' => $agent['mcp_servers']]],
        );
    }

    /** Adds to the session the documents of the work it does not have yet. */
    public function mount(array $mission): void
    {
        $path = '/sessions/' . ManagedAgentsClient::id($mission['payload']['session_id']) . '/resources';
        $mounted = [];
        foreach ($this->client->pages($path) as $resource) {
            $mounted[basename((string) ($resource['mount_path'] ?? ''))] = true;
        }
        foreach ($this->files($mission, $mounted) as $file) {
            $this->client->request('POST', $path, $file);
        }
    }

    /**
     * The work's files, uploaded and ready to mount.
     *
     * @param array<string,bool> $mounted by name, those the session has already
     * @return list<array{type:string,file_id:string,mount_path:string}>
     */
    private function files(array $mission, array $mounted = []): array
    {
        $environment = $mission['payload']['configuration']['profile']['environment'];
        $given = array_filter(
            $environment['files'] ?? [],
            static fn (array $file): bool => !isset($mounted[basename($file['path'])]),
        );
        $resources = [];
        foreach ([...$given, ...$this->inputs->files($mission, false, $mounted)] as $file) {
            $fileId = $file['file_id'] ?? null;
            if (($file['type'] ?? '') === 'inline') {
                $bytes = base64_decode($file['data'], true);
                if ($bytes === false) {
                    throw new MissionException('invalid_inline_file', 422);
                }
                $fileId = $this->resources->upload($mission, basename($file['path']), $bytes);
            }
            if (!$fileId) {
                throw new MissionException('invalid_input_file', 422);
            }
            $resources[] = ['type' => 'file', 'file_id' => $fileId, 'mount_path' => '/' . basename($file['path'])];
        }

        return $resources;
    }

    /**
     * What goes with a person's message (MissionContext). Read once and kept with the message: the text says
     * the time, and a message sent again must be word for word the same.
     *
     * @param array<string,string> $told what the session heard already
     * @return array{text:string,images:list<string>,told:array<string,string>}
     */
    public function context(array $mission, array $told = []): array
    {
        return $this->context->block($mission, $told);
    }

    /** A message as the session receives it: what goes with it, the words themselves, then the images. */
    public function message(array $mission, array $command): array
    {
        $payload = $command['payload'];
        $content = isset($payload['context']) ? [['type' => 'text', 'text' => $payload['context']['text']]] : [];
        $content[] = ['type' => 'text', 'text' => $payload['text']];
        $shown = $payload['context']['images'] ?? [];
        foreach ($shown === [] ? [] : $this->inputs->images($mission, $shown) as $image) {
            preg_match('#^data:([^;]+);base64,(.+)$#s', $image, $match);
            $content[] = self::image($match[1], $match[2]);
        }
        // Contact sheets of the takes that just came back (t14) ride along as images.
        foreach ((array) ($payload['images'] ?? []) as $image) {
            if (is_array($image) && isset($image['media_type'], $image['data'])) {
                $content[] = self::image($image['media_type'], $image['data']);
            }
        }

        return ['type' => 'user.message', 'content' => $content];
    }

    /**
     * The events that open a turn: the message, or the outcome to reach when the Agent works against a rubric.
     *
     * @return list<array<string,mixed>>
     */
    public function opening(array $mission, array $command): array
    {
        $message = $this->message($mission, $command);
        $outcome = $mission['payload']['configuration']['profile']['anthropic']['outcome'] ?? null;
        if ($outcome === null) {
            return [$message];
        }
        $texts = array_column($message['content'], 'text');
        $seen = count($texts) < count($message['content']);

        return [...($seen ? [$message] : []), ['type' => 'user.define_outcome',
            // The images only travel in a message; the text is then said once more, without its context.
            'description' => $seen ? $command['payload']['text'] : implode("\n\n", $texts),
            'rubric' => ['type' => 'text', 'content' => $outcome['rubric']],
            'max_iterations' => $outcome['max_iterations'] ?? 3]];
    }

    private static function image(string $type, string $data): array
    {
        return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $type, 'data' => $data]];
    }

    private function agent(
        array $mission,
        string $model,
        string $guide,
        array $skills,
        array $definitions,
        string $url,
        array $external,
        ?array $modelOptions = null,
    ): array {
        $p = $mission['payload']['configuration']['profile'];
        $mode = $mission['payload']['authorization_mode'] ?? AuthorizationMode::DEFAULT;
        $native = $p['native_tools'] ?? [];
        // Les documents d'un travail sont montés en fichiers, qu'Anthropic refuse sans
        // l'outil de lecture (23/09 : « file resources require the read tool »). Un Agent
        // sans outils Claude reçoit donc la seule lecture, et rien d'autre ; dès le début, car une
        // liste d'outils qui change en cours de discussion la fait relire en entier au prix fort.
        if (!in_array('agent_toolset_20260401', array_column($native, 'type'), true)) {
            $native[] = ['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => false], 'configs' => [['name' => 'read', 'enabled' => true]]];
        }
        foreach ($native as &$set) {
            $set['default_config']['permission_policy'] = ['type' => match ($mode) { AuthorizationMode::BYPASS, AuthorizationMode::ACCEPT_EDITS => 'always_allow', AuthorizationMode::AUTO => 'auto', default => 'always_ask' }];
            $configs = [];
            foreach ($set['configs'] ?? [] as $config) { $configs[$config['name']] = $config; unset($configs[$config['name']]['permission_policy']); }
            foreach (['read', 'glob', 'grep', 'web_search', 'web_fetch'] as $read) { $configs[$read] = ($configs[$read] ?? ['name' => $read]) + ['permission_policy' => ['type' => 'always_allow']]; }
            // « Demander mon accord » porte sur ce qui touche la personne : ses documents, ses
            // connecteurs, ses connexions MCP, ses crédits. Le bac à sable de l'Agent n'est pas à elle :
            // y demander l'accord pour chaque commande bloquait un montage vidéo sur « echo » (recette 26/09).
            // A plan needs it too, to open a spreadsheet or to count. And a mode only changes who decides, never the
            // list: Claude reads the whole conversation again at full price when a tool comes or goes (24/12).
            foreach (['bash', 'write', 'edit'] as $sandbox) {
                $configs[$sandbox] = ($configs[$sandbox] ?? ['name' => $sandbox])
                    + ['permission_policy' => ['type' => $mode === AuthorizationMode::AUTO ? 'auto' : 'always_allow']];
            }
            // On the open web, a fetched page could steer a command that sends the sandbox's files out:
            // Anthropic judges each command and refuses the risky ones (09/10); each address opened too, as its
            // guide to a secure deployment asks: an address can carry data to the site it leads to (25/12).
            foreach (Profile::networking($p)['type'] === 'unrestricted' ? ['bash', 'web_fetch'] : [] as $open) {
                $configs[$open] = ['permission_policy' => ['type' => 'auto']] + $configs[$open];
            }
            $set['configs'] = array_values($configs);
        }
        unset($set);
        $servers = $external['servers'];
        $native = [...$native, ...$external['tools']];
        if ($definitions !== [] && $url === '') {
            foreach ($definitions as $d) {
                $native[] = ['type' => 'custom', 'name' => $d['name'], 'description' => $d['description'], 'input_schema' => self::normalizeInputSchema($d['inputSchema'])];
            }
        } elseif ($definitions !== []) {
            $servers[] = ['type' => 'url', 'name' => 'avatawork', 'url' => $url];
            $native[] = ['type' => 'mcp_toolset', 'mcp_server_name' => 'avatawork', 'default_config' => ['enabled' => false],
                'configs' => array_map(fn ($d) => ['name' => $d['name'], 'enabled' => true, 'permission_policy' => ['type' => 'always_allow']], $definitions)];
        }
        return ['model' => ['id' => $this->resources->model($mission, $model)] + ($modelOptions ?? $p['anthropic']['model_options'] ?? []),
            'system' => self::system($guide, $external['labels'] ?? []),
            'tools' => $native, 'mcp_servers' => $servers, 'skills' => $skills];
    }

    /** Everything the Agent is told once. */
    private static function system(string $guide, array $labels): string
    {
        $connections = array_map(
            static fn (string $server, string $label): string => $label . ' (serveur ' . $server . ')',
            array_keys($labels),
            $labels,
        );

        $linked = $connections === []
            ? ''
            : "\n\nApplications reliées par l'espace : " . implode(' ; ', $connections) . '.';

        // g02: the platform's content rules come first, above the Agent's own recipe.
        return PersonalizationBuilder::CONTENT_RULES . "\n\n" . $guide . $linked;
    }

    /**
     * PHP json_decode(..., true) turns empty JSON objects ("properties": {}) into empty arrays ([]),
     * which json_encode re-serializes as "properties": [] and Anthropic Managed Agents rejects with HTTP 400.
     */
    public static function normalizeInputSchema(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        if (array_is_list($node)) {
            return array_map([self::class, 'normalizeInputSchema'], $node);
        }
        foreach ($node as $key => $value) {
            if (in_array($key, ['properties', 'patternProperties', 'definitions', '$defs', 'dependentSchemas'], true) && $value === []) {
                $node[$key] = new \stdClass();
            } else {
                $node[$key] = self::normalizeInputSchema($value);
            }
        }
        if (($node['type'] ?? null) === 'object' && !array_key_exists('properties', $node)) {
            $node['properties'] = new \stdClass();
        }
        return $node;
    }
}
