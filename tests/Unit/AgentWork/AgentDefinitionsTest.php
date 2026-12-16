<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\{AgentComposition, AgentDefinitions, AgentManagedResources};
use AgentWork\Domain\{AuthorizationMode, MissionException, Provider};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use User\Domain\Entities\AdminRoleEntity;
use User\Domain\ValueObjects\AdminPermission;

final class AgentDefinitionsTest extends TestCase
{
    private MissionStore $store;
    private AgentDefinitions $agents;
    private $admin;
    private $workspace;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }

        $this->store = new MissionStore($db);
        [$this->admin, $this->workspace] = Fixtures::userAndWorkspace();
        $this->admin->setAdminRole(AdminRoleEntity::superAdministrator());
        $profile = ['provider' => Provider::OPENAI, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [],
            'environment' => ['type' => 'none'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('gpt-agent', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'gpt-agent', ['model' => 'gpt-agent', 'profile' => $profile], status: 'published');
        $this->agents = new AgentDefinitions($this->store, new AgentComposition(new RuntimeProfile(['models' => ['gpt-agent' => $profile]], $this->store), $this->store));
    }

    public function testAdministratorCanCreateListReadAndUpdateAnAgent(): void
    {
        $created = $this->agents->save($this->admin, [
            'name' => 'Agent recette',
            'usage' => 'Préparer une recette de tests et vérifier les résultats.',
            'provider' => Provider::OPENAI,
            'model' => 'gpt-agent',
            'instructions' => 'Prépare la recette.',
            'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]),
            'status' => 1,
        ], 'create-agent');

        self::assertSame('Agent recette', $created['name']);
        self::assertSame(Provider::OPENAI, $created['provider']);
        self::assertSame([], $created['resources']);
        self::assertSame('gpt-agent', $created['execution_profile']['model']);
        self::assertSame($created['id'], $this->agents->resolveForMission($created['id'])['id']);
        self::assertSame([[
            'id' => $created['id'], 'name' => 'Agent recette', 'usage' => 'Préparer une recette de tests et vérifier les résultats.', 'avoid' => '', 'description' => '', 'role' => '', 'avatar' => null,
            'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'modes' => AuthorizationMode::OFFERED, 'default_mode' => AuthorizationMode::MANUAL, 'workspace_ids' => [], 'connectors' => [], 'mcp' => ['accepts' => false], 'automation' => ['enabled' => true, 'max_credits' => null, 'hourly' => false], 'asks_budget' => false, 'dreams' => false,
        ]], $this->agents->available());
        self::assertCount(1, $this->agents->all($this->admin));
        self::assertSame($created['id'], $this->agents->read($this->admin, $created['id'])['id']);

        $updated = $this->agents->save($this->admin, [
            'name' => 'Agent recette Claude',
            'provider' => Provider::ANTHROPIC,
            'model' => 'claude-agent',
            'instructions' => 'Prépare et vérifie la recette.',
            'resources' => ['skill:document'],
            'environment' => null,
            'status' => 0,
            'revision' => $created['revision'],
        ], 'update-agent', $created['id']);

        self::assertSame('Agent recette Claude', $updated['name']);
        self::assertSame(0, $updated['status']);
        self::assertGreaterThan($created['revision'], $updated['revision']);
    }

    public function testANewProfileOfTheModelIsTakenUpByItsActiveAgents(): void
    {
        // Recette t07 (30/09) : republier un profil arrêtait les routines de ses Agents jusqu'à un réenregistrement à la main.
        $base = ['usage' => 'Préparer une recette.', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'X.', 'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']])];
        $active = $this->agents->save($this->admin, $base + ['name' => 'Actif', 'status' => 1], 'active');
        $idle = $this->agents->save($this->admin, $base + ['name' => 'En pause', 'status' => 0], 'idle');
        foreach ($this->store->all('runtime_profile', 'platform') as $row) { $profile = $row['payload']['profile']; }
        $profile['instructions'] = 'Recette, version 2.';
        $profile['qualification']['fingerprint'] = RuntimeProfile::combination('gpt-agent', $profile);
        foreach ($this->store->all('runtime_profile', 'platform') as $row) { $row['status'] = 'retired'; $this->store->save($row); }
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'gpt-agent-v2', ['model' => 'gpt-agent', 'profile' => $profile], status: 'published');
        try { $this->agents->resolveForMission($active['id']); self::fail('the new profile must be taken up'); }
        catch (MissionException $e) { self::assertSame('agent_republication_required', $e->reason); }

        self::assertSame(['republished' => ['Actif'], 'failed' => []], $this->agents->republishModel($this->admin, 'gpt-agent', 'v2'));
        self::assertSame($active['id'], $this->agents->resolveForMission($active['id'])['id']);
        self::assertSame($idle['revision'], $this->agents->read($this->admin, $idle['id'])['revision'], 'an Agent set aside is left alone');
    }

    public function testTheAgentKeepsToItsWorkspacesModesAndActions(): void
    {
        $environment = 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]);
        $agent = $this->agents->save($this->admin, [
            'name' => 'Rapports', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'Rédige.',
            'resources' => [], 'environment' => $environment, 'status' => true, 'description' => 'Rédige des rapports.',
            'modes' => [AuthorizationMode::MANUAL, AuthorizationMode::PLAN], 'default_mode' => AuthorizationMode::PLAN,
            'workspace_ids' => ['00000000-0000-0000-0000-00000000abcd'],
        ], 'scoped-agent');

        // Hors de ses espaces, l'Agent n'est ni proposé ni lançable.
        self::assertSame([], $this->agents->availableFor($this->workspace));
        try { $this->agents->resolveForMission($agent['id'], $this->workspace); self::fail('Un espace hors périmètre a lancé l’agent.'); }
        catch (MissionException $error) { self::assertSame('agent_not_available', $error->reason); }

        $definition = $this->store->get($agent['id'], 'platform')['payload'];
        self::assertSame(AuthorizationMode::PLAN, AgentDefinitions::authorizationMode($definition, null, false));
        self::assertSame(AuthorizationMode::MANUAL, AgentDefinitions::authorizationMode($definition, AuthorizationMode::MANUAL, false));
        foreach ([[AuthorizationMode::BYPASS, false, 'authorization_mode_not_allowed'], [null, true, 'agent_unattended_not_allowed']] as [$mode, $unattended, $reason]) {
            try { AgentDefinitions::authorizationMode($definition, $mode, $unattended); self::fail('Un mode interdit est passé.'); }
            catch (MissionException $error) { self::assertSame($reason, $error->reason); }
        }

        // Ouvert à tous, il redevient proposé ; une action inconnue du modèle est refusée.
        $open = $this->agents->save($this->admin, ['workspace_ids' => [], 'revision' => $agent['revision']] + $agent, 'open-agent', $agent['id']);
        self::assertSame($open['id'], $this->agents->availableFor($this->workspace)[0]['id']);
        $this->expectExceptionMessage('agent_tool_unavailable');
        $this->agents->save($this->admin, ['tools' => ['send_everything'], 'revision' => $open['revision']] + $open, 'tool-agent', $open['id']);
    }

    public function testAnAgentMayDropAnEngineToolButNotAddAnUnqualifiedOne(): void
    {
        $search = ['type' => 'web_search'];
        $profile = ['provider' => Provider::OPENAI, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [], 'native_tools' => [$search],
            'environment' => ['type' => 'none'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('gpt-search', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'gpt-search', ['model' => 'gpt-search', 'profile' => $profile], status: 'published');
        $composition = new AgentComposition(new RuntimeProfile(['models' => ['gpt-search' => $profile]], $this->store), $this->store);
        $environment = 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]);
        $tool = 'native_tool:' . MissionStore::fingerprint([Provider::OPENAI, $search]);

        // Sans la recherche web : restriction couverte par la preuve du profil.
        $reduced = $composition->compileAdministrative('gpt-search', [], $environment);
        self::assertSame([], $reduced['native_tools']);
        self::assertSame(RuntimeProfile::combination('gpt-search', $profile), $reduced['qualification']['reduced_from']);
        self::assertSame($search, $composition->compileAdministrative('gpt-search', [$tool], $environment)['native_tools'][0]);

        // Une ressource publiée ailleurs que dans ce profil demande une qualification.
        $managed = (new AgentManagedResources($this->store))->publish($this->admin, [
            'name' => 'Recherche restreinte', 'kind' => 'native_tool', 'provider' => Provider::OPENAI,
            'definition' => ['type' => 'web_search', 'allowed_domains' => ['example.org']],
        ], 'managed-search');
        $this->expectExceptionMessage('agent_composition_test_required');
        $composition->compileAdministrative('gpt-search', ['managed:' . $managed['id']], $environment);
    }

    /** Décision du 27/09 : compétences et collaborateurs s'ajoutent sans requalifier le modèle, le moteur les accepte à l'enregistrement. */
    public function testAnAgentMayAddSkillsThatTheEngineChecksWhenItIsSaved(): void
    {
        $resources = new AgentManagedResources($this->store);
        $sandbox = ['type' => 'sandbox', 'name' => 'rapport-agence', 'archive' => str_repeat('a', 64), 'version' => str_repeat('a', 12)];
        $skill = $resources->publish($this->admin, ['name' => 'rapport-agence', 'kind' => 'skill', 'provider' => 'all', 'definition' => ['name' => 'rapport-agence', 'sha256' => 'x',
            'targets' => [Provider::OPENAI => $sandbox]]], 'skill');
        $collaborator = $resources->publish($this->admin, ['name' => 'Relecteur', 'kind' => 'collaborator', 'provider' => Provider::OPENAI,
            'definition' => ['type' => 'specialist', 'model' => 'gpt-agent', 'instructions' => 'Relis.']], 'collaborator');
        $composition = new AgentComposition(new RuntimeProfile(['models' => []], $this->store), $this->store);
        $environment = 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]);

        $profile = $composition->compileAdministrative('gpt-agent', ['managed:' . $skill['id'] . '@' . Provider::OPENAI], $environment);
        self::assertSame([$sandbox], $profile['environment']['skills']);
        self::assertArrayHasKey('composed_from', $profile['qualification']);

        try { $composition->compileAdministrative('gpt-agent', ['managed:' . $collaborator['id']], $environment); self::fail(); }
        catch (MissionException $e) { self::assertSame('collaborators_need_claude', $e->reason); }

        // Sans moteur pour vérifier, l'Agent n'est pas enregistré.
        $this->expectExceptionMessage('provider_adapter_unavailable');
        $this->agents->save($this->admin, ['name' => 'Rapports', 'usage' => 'Rédiger des rapports clients mis en forme.', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent',
            'instructions' => 'Rédige.', 'resources' => ['managed:' . $skill['id'] . '@' . Provider::OPENAI], 'environment' => $environment, 'status' => 1], 'rapports');
    }

    public function testAClaudeAgentKeepsTheReadToolWhenItHasSkills(): void
    {
        $toolset = ['type' => 'agent_toolset_20260401', 'default_config' => ['enabled' => true]];
        $profile = ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [], 'native_tools' => [$toolset], 'anthropic' => ['skills' => []],
            'environment' => ['type' => 'anthropic_hosted'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'web_search' => 0, 'cache_write_5m' => 1, 'cache_write_1h' => 1, 'runtime_second' => 0, 'credits_per_usd' => 100]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('claude-agent', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'claude-agent', ['model' => 'claude-agent', 'profile' => $profile], status: 'published');
        $skill = (new AgentManagedResources($this->store))->publish($this->admin, ['name' => 'Word', 'kind' => 'skill', 'provider' => Provider::ANTHROPIC,
            'definition' => ['type' => 'anthropic', 'skill_id' => 'docx', 'version' => 'skver_1']], 'docx');
        $composition = new AgentComposition(new RuntimeProfile(['models' => []], $this->store), $this->store);
        $environment = 'environment:' . MissionStore::fingerprint([Provider::ANTHROPIC, ['type' => 'anthropic_hosted']]);
        $tools = 'native_tool:' . MissionStore::fingerprint([Provider::ANTHROPIC, $toolset]);

        self::assertSame('docx', $composition->compileAdministrative('claude-agent', [$tools, 'managed:' . $skill['id']], $environment)['anthropic']['skills'][0]['skill_id']);
        $this->expectExceptionMessage('skills_need_engine_tools');
        $composition->compileAdministrative('claude-agent', ['managed:' . $skill['id']], $environment);
    }

    public function testAClaudeAgentCarriesItsOwnFinalGrid(): void
    {
        // t14, 28/09 : la grille finale n'existait que dans le profil partagé d'un modèle.
        $profile = ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [], 'anthropic' => ['skills' => []],
            'environment' => ['type' => 'anthropic_hosted'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'web_search' => 0, 'cache_write_5m' => 1, 'cache_write_1h' => 1, 'runtime_second' => 0, 'credits_per_usd' => 100]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('claude-agent', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'claude-agent', ['model' => 'claude-agent', 'profile' => $profile], status: 'published');
        $agents = new AgentDefinitions($this->store, new AgentComposition(new RuntimeProfile(['models' => []], $this->store), $this->store));
        $base = ['name' => 'Studio', 'provider' => Provider::ANTHROPIC, 'model' => 'claude-agent', 'instructions' => 'Réalise.', 'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::ANTHROPIC, ['type' => 'anthropic_hosted']]), 'status' => true];

        $agent = $agents->save($this->admin, $base + ['outcome' => ['rubric' => 'Le produit est identique sur tous les plans.', 'max_iterations' => 2]], 'graded');
        self::assertSame(['rubric' => 'Le produit est identique sur tous les plans.', 'max_iterations' => 2], $agent['execution_profile']['profile']['anthropic']['outcome']);
        // The launch recompiles the profile: the grid must not look like a stale composition.
        self::assertSame($agent['execution_profile']['profile']['anthropic']['outcome'], $agents->resolveForMission($agent['id'])['execution_profile']['profile']['anthropic']['outcome']);
        // An empty grid means none.
        self::assertArrayNotHasKey('outcome', $agents->save($this->admin, $base + ['outcome' => ['rubric' => '  ']], 'ungraded')['execution_profile']['profile']['anthropic']);
        // OpenAI has no such grid.
        $this->expectExceptionMessage('invalid_agent_definition');
        $this->agents->save($this->admin, ['name' => 'X', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'X.', 'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]), 'status' => true, 'outcome' => ['rubric' => 'X']], 'openai-graded');
    }

    public function testAClaudeAgentMayBeClosedToItsOwnSites(): void
    {
        // 09/10 : sans liste, l'Agent a tout le web ; avec, son bac à sable et ses outils web s'y tiennent.
        $profile = ['provider' => Provider::ANTHROPIC, 'qualified' => true, 'instructions' => 'Recette.', 'tools' => [], 'anthropic' => ['skills' => []],
            'environment' => ['type' => 'anthropic_hosted'], 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'web_search' => 0, 'cache_write_5m' => 1, 'cache_write_1h' => 1, 'runtime_second' => 0, 'credits_per_usd' => 100]];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('claude-agent', $profile)];
        $this->store->create('runtime_profile', 'platform', (string) $this->admin->getId(), 'claude-agent', ['model' => 'claude-agent', 'profile' => $profile], status: 'published');
        $agents = new AgentDefinitions($this->store, new AgentComposition(new RuntimeProfile(['models' => []], $this->store), $this->store));
        $base = ['name' => 'Analyste', 'provider' => Provider::ANTHROPIC, 'model' => 'claude-agent', 'instructions' => 'Cherche.', 'resources' => [],
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::ANTHROPIC, ['type' => 'anthropic_hosted']]), 'status' => true];

        $agent = $agents->save($this->admin, $base + ['allowed_hosts' => ['INSEE.fr', ' *.worldbank.org ', 'insee.fr', '']], 'closed');
        self::assertSame(['insee.fr', '*.worldbank.org'], $agent['allowed_hosts']);
        self::assertSame(['type' => 'limited', 'allowed_hosts' => ['insee.fr', '*.worldbank.org'], 'allow_mcp_servers' => true], $agent['execution_profile']['profile']['environment']['config']['networking']);
        self::assertSame($agent['execution_profile']['profile'], $agents->resolveForMission($agent['id'])['execution_profile']['profile'], 'the launch recompiles the same profile');
        self::assertArrayNotHasKey('config', $agents->save($this->admin, $base + ['allowed_hosts' => []], 'open')['execution_profile']['profile']['environment']);
        foreach (['https://insee.fr', 'insee.fr/stats', 'insee.fr:443', 'localhost'] as $bad) {
            try { $agents->save($this->admin, $base + ['allowed_hosts' => [$bad]], 'bad-' . md5($bad)); self::fail($bad); }
            catch (\AgentWork\Domain\MissionException $e) { self::assertSame('invalid_allowed_hosts', $e->reason, $bad); }
        }
    }

    public function testDefinitionRejectsUnsupportedProviderAndInvalidResources(): void
    {
        $this->expectException(MissionException::class);
        $this->agents->save($this->admin, [
            'name' => 'Agent', 'provider' => 'other', 'model' => 'model',
            'instructions' => '', 'resources' => [['bad']],
        ], 'invalid-agent');
    }

    public function testTheAgentHasARoleAndAFaceStoredAsAnAddress(): void
    {
        $input = ['name' => 'Rapports', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent', 'instructions' => 'Rédige.', 'resources' => [], 'status' => 0];
        $saved = $this->agents->save($this->admin, $input + ['role' => 'Rédacteur', 'avatar' => 'https://cdn.example.test/a.webp'], 'face');
        self::assertSame(['Rédacteur', 'https://cdn.example.test/a.webp'], [$saved['role'], $saved['avatar']]);

        // Une image brute ne passe que par l'API d'administration, qui la stocke d'abord.
        $this->expectException(MissionException::class);
        $this->agents->save($this->admin, $input + ['avatar' => 'iVBORw0KGgo='], 'raw-face');
    }

    public function testActiveDefinitionRejectsAWithdrawnResourceOrModel(): void
    {
        $this->expectExceptionMessage('agent_model_not_available');
        $this->agents->save($this->admin, [
            'name' => 'Agent', 'provider' => Provider::OPENAI, 'model' => 'withdrawn', 'instructions' => 'Test.',
            'resources' => [], 'environment' => 'environment:missing', 'status' => true,
        ], 'withdrawn-model');
    }

    public function testEditingAResourceCreatesAnImmutableSuccessor(): void
    {
        $resources = new AgentManagedResources($this->store);
        $first = $resources->publish($this->admin, [
            'name' => 'Documents', 'kind' => 'skill', 'provider' => Provider::ANTHROPIC,
            'workspace_ids' => ['00000000-0000-0000-0000-000000000001'],
            'definition' => ['type' => 'anthropic', 'skill_id' => 'documents', 'version' => '1'],
        ], 'resource-first');
        $second = $resources->save($this->admin, [
            'name' => 'Documents v2', 'kind' => 'skill', 'provider' => Provider::ANTHROPIC,
            'workspace_ids' => $first['workspace_ids'], 'revision' => $first['revision'],
            'definition' => ['type' => 'anthropic', 'skill_id' => 'documents', 'version' => '2'],
        ], 'resource-second', $first['id']);

        self::assertNotSame($first['id'], $second['id']);
        // A skill's earlier version stays usable until each Agent moves on (27/09); it is offered as replaced.
        self::assertSame('published', $this->store->get($first['id'], 'platform')['status']);
        self::assertSame($first['id'], $second['previous_version_id']);
        self::assertSame($first['workspace_ids'], $second['workspace_ids']);
    }

    /** A shared workspace whose plan lets its owner make $cap Agents, and a starting model to make them from. */
    private function sharedWorkspace(?int $cap = 3): array
    {
        [$owner] = Fixtures::userAndWorkspace();
        $shared = $owner->createWorkspace(new \Workspace\Domain\ValueObjects\Name('Agence'));
        $plan = new \Billing\Domain\Entities\PlanEntity(new \Billing\Domain\ValueObjects\Title('Équipe'), new \Billing\Domain\ValueObjects\Price(0), \Billing\Domain\ValueObjects\BillingCycle::MONTHLY);
        $plan->setConfig(new \Billing\Domain\ValueObjects\PlanConfig(['owned_agents' => $cap]));
        $shared->subscribe(new \Billing\Domain\Entities\SubscriptionEntity($shared, $plan->getSnapshot()));
        $model = $this->agents->save($this->admin, [
            'name' => 'Rédacteur', 'description' => 'Écrit des textes.', 'provider' => Provider::OPENAI, 'model' => 'gpt-agent',
            'instructions' => 'Règles de la maison.', 'resources' => [], 'client_template' => true, 'status' => 1,
            'environment' => 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]),
            'automation' => ['enabled' => true, 'max_credits' => 200],
        ], 'starting-model');

        return [$owner, $shared, $model];
    }

    /** 11/11: the owner of a shared workspace makes Agents that live in that workspace only. */
    public function testTheOwnerOfASharedWorkspaceKeepsAgentsOfItsOwn(): void
    {
        [$owner, $shared, $model] = $this->sharedWorkspace();
        $input = [
            'template_id' => $model['id'], 'name' => 'Relecteur', 'instructions' => 'Relis.',
            // What the form says of where it lives, or of its engine, is never believed.
            'workspace_ids' => [], AgentDefinitions::HOME => 'elsewhere', 'model' => 'another', 'client_template' => true,
        ];
        $agent = $this->agents->saveForWorkspace($owner, $shared, $input, 'own-agent');

        self::assertSame([(string) $shared->getId()], $agent['workspace_ids']);
        self::assertSame((string) $shared->getId(), $agent[AgentDefinitions::HOME]);
        self::assertSame('gpt-agent', $agent['model']);
        self::assertArrayNotHasKey('client_template', $agent);
        // Its own words come after the model's, which it cannot take out.
        self::assertSame("Règles de la maison.\n\nRelis.", $agent['instructions']);
        self::assertSame('Relis.', $agent['own_instructions']);
        self::assertSame($model['id'], $agent['template_id']);
        // Not asked for, working alone is off, said in full.
        self::assertSame(['enabled' => false, 'max_credits' => null, 'hourly' => false], $agent['automation']);
        self::assertSame(['Relecteur'], array_column($this->agents->ownedBy($owner, $shared), 'name'));
        // Offered in its workspace, nowhere else.
        self::assertSame($agent['id'], $this->agents->resolveForMission($agent['id'], $shared)['id']);
        try {
            $this->agents->resolveForMission($agent['id'], $this->workspace);
            self::fail('offered to another workspace');
        } catch (MissionException $error) {
            self::assertSame('agent_not_available', $error->reason);
        }

        // An administrator repairs it: it stays its workspace's, made from the same model.
        $repaired = $this->agents->save($this->admin, ['name' => 'Relecteur 2', 'workspace_ids' => [], 'revision' => $agent['revision']] + $agent, 'repair', $agent['id']);
        self::assertSame((string) $shared->getId(), $repaired[AgentDefinitions::HOME]);
        self::assertSame([(string) $shared->getId()], $repaired['workspace_ids']);
        self::assertSame($model['id'], $repaired['template_id']);

        // The platform's own Agents are not the owner's to change or remove.
        foreach ([fn () => $this->agents->saveForWorkspace($owner, $shared, ['revision' => $model['revision']] + $input, 'steal', $model['id']),
            fn () => $this->agents->deleteForWorkspace($owner, $shared, $model['id'], false)] as $attempt) {
            try {
                $attempt();
                self::fail('a platform Agent changed by a workspace owner');
            } catch (MissionException $error) {
                self::assertSame('agent_definition_not_found', $error->reason);
            }
        }

        // The workspace goes: its Agents go with it, the platform's stay.
        self::assertSame(1, $this->agents->deleteAllOf((string) $shared->getId()));
        self::assertSame(['Rédacteur'], array_column($this->agents->all($this->admin), 'name'));
    }

    public function testOnlyTheOwnerOfASharedWorkspaceMakesAgents(): void
    {
        [$owner, $shared] = $this->sharedWorkspace();
        [$member, $personal] = Fixtures::userAndWorkspace();

        foreach ([[$member, $personal], [$member, $shared]] as [$user, $workspace]) {
            try {
                $this->agents->ownedBy($user, $workspace);
                self::fail('Agents made outside a shared workspace one owns');
            } catch (MissionException $error) {
                self::assertSame('workspace_owner_required', $error->reason);
            }
        }
        self::assertSame([], $this->agents->ownedBy($owner, $shared));
    }

    /** 11/11: an owner starts from a model an administrator marked, within what the plan allows. */
    public function testAnOwnersAgentStartsFromAModelWithinThePlan(): void
    {
        [$owner, $shared, $model] = $this->sharedWorkspace(1);
        // A model says what an owner needs to choose, nothing of its engine or its instructions.
        self::assertSame([[
            'id' => $model['id'], 'name' => 'Rédacteur', 'description' => 'Écrit des textes.', 'usage' => '', 'role' => '', 'avatar' => null,
            'tools' => [], 'automation' => true,
        ]], $this->agents->startingModels());

        self::assertTrue($this->agents->mayMake($owner, $shared));
        $refused = function (array $input, string $reason, string $key): void {
            try {
                $this->agents->saveForWorkspace(...$input);
                self::fail($key);
            } catch (MissionException $error) {
                self::assertSame($reason, $error->reason, $key);
            }
        };
        $form = ['template_id' => $model['id'], 'name' => 'Relecteur', 'instructions' => 'Relis.'];
        // Not a starting model: an ordinary Agent of the platform, or nothing.
        $plain = $this->agents->save($this->admin, ['client_template' => false, 'name' => 'Interne'] + $model, 'plain');
        $refused([$owner, $shared, ['template_id' => $plain['id']] + $form, 'k1'], 'agent_template_not_found', 'an ordinary Agent taken as a model');
        // No starting model is an Agent made from scratch (14/11): it needs a model of the plan.
        $refused([$owner, $shared, ['template_id' => ''] + $form, 'k2'], 'agent_model_not_available', 'no model');
        // An action the model does not have; working alone without a budget.
        $refused([$owner, $shared, ['tools' => ['delete_everything']] + $form, 'k3'], 'agent_tool_unavailable', 'an action added');
        $refused([$owner, $shared, ['automation' => ['enabled' => true]] + $form, 'k4'], 'agent_budget_required', 'alone without a budget');

        // Working alone under a budget, never above the model's.
        $agent = $this->agents->saveForWorkspace($owner, $shared, ['automation' => ['enabled' => true, 'max_credits' => 5000]] + $form, 'k5');
        self::assertSame(['enabled' => true, 'max_credits' => 200, 'hourly' => false], $agent['automation']);
        // Lot 4: who may make one more, as the Processes chat is told.
        self::assertFalse($this->agents->mayMake($owner, $shared));
        self::assertFalse($this->agents->mayMake($this->admin, $shared));
        // The plan allows one: a second is refused, the first still changes.
        $refused([$owner, $shared, ['name' => 'Second'] + $form, 'k6'], 'agent_cap_reached', 'above the plan');
        $changed = $this->agents->saveForWorkspace($owner, $shared, ['name' => 'Relecteur 2', 'revision' => $agent['revision']] + $form, 'k7', $agent['id']);
        self::assertSame('Relecteur 2', $changed['name']);
    }

    /** 14/11 (Yves): the owner makes an Agent from scratch, on the base an administrator set once per engine. */
    public function testAnOwnerMakesAnAgentFromScratchOnThePlatformsBase(): void
    {
        [$owner, $shared] = $this->sharedWorkspace();
        $input = ['name' => 'Suivi prospects', 'model' => 'gpt-agent', 'instructions' => 'Suis mes prospects.',
            'gestures' => ['folder_give_task'], 'run_budget' => 300,
            // The engine is never the owner's to set.
            'environment' => 'environment:forged', 'resources' => ['skill:forged'], 'provider' => Provider::ANTHROPIC];

        // No base for this engine yet: nothing made from scratch, and the sheet offers no model.
        self::assertSame([], $this->agents->scratchModels($shared));
        try {
            $this->agents->saveForWorkspace($owner, $shared, $input, 'scratch-none');
            self::fail('An Agent made from scratch needs the base.');
        } catch (MissionException $e) {
            self::assertSame('agent_base_required', $e->reason);
        }

        $environment = 'environment:' . MissionStore::fingerprint([Provider::OPENAI, ['type' => 'none']]);
        (new RuntimeProfile([], $this->store))->configure('client_base', [Provider::OPENAI => ['environment' => $environment, 'resources' => []]], (string) $this->admin->getId());
        // The sheet offers the models whose engine has a base, with the actions each gives.
        self::assertSame(['gpt-agent'], array_column($this->agents->scratchModels($shared), 'id'));
        $agent = $this->agents->saveForWorkspace($owner, $shared, $input, 'scratch');
        // Working alone always has a cap, which is the owner's to set.
        try {
            $this->agents->saveForWorkspace($owner, $shared, ['automation' => ['enabled' => true]] + $input, 'scratch-alone');
            self::fail('Working alone needs a budget.');
        } catch (MissionException $e) {
            self::assertSame('agent_budget_required', $e->reason);
        }

        self::assertSame(Provider::OPENAI, $agent['provider']);
        self::assertSame($environment, $agent['environment']);
        self::assertSame([], $agent['resources']);
        self::assertSame('Suis mes prospects.', $agent['instructions']);
        // Nothing to tick since 15/11: every gesture and every action of the model; « Access in Portia » decides.
        self::assertSame(\AgentWork\Application\MissionGestures::NAMES, $agent['gestures']);
        self::assertSame([], $agent['gestures_ask']);
        self::assertArrayNotHasKey('tools', array_filter($agent, static fn ($v) => $v !== null));
        self::assertEquals(300, $agent['run_budget']);
        self::assertSame([(string) $shared->getId()], $agent['workspace_ids']);
        // Edited later, it stays made from scratch.
        $changed = $this->agents->saveForWorkspace($owner, $shared, ['name' => 'Prospects', 'revision' => $agent['revision']] + $input, 'scratch-2', $agent['id']);
        self::assertSame('Prospects', $changed['name']);
        self::assertSame($environment, $changed['environment']);
        // A base that is not a base is refused.
        $this->expectException(MissionException::class);
        (new RuntimeProfile([], $this->store))->configure('client_base', ['somebody' => ['environment' => 'x']], (string) $this->admin->getId());
    }

    /** 14/11, step 3: a starting model is copied into the owner's sheet; the copy is theirs and keeps the model's engine. */
    public function testAnOwnerCopiesAStartingModelAndChangesIt(): void
    {
        [$owner, $shared, $model] = $this->sharedWorkspace();
        $sheet = $this->agents->copyOf($model['id']);
        self::assertSame(['Rédacteur', 'Règles de la maison.', 'gpt-agent', true, 200.0],
            [$sheet['name'], $sheet['instructions'], $sheet['model'], $sheet['automation'], (float) $sheet['max_credits']]);

        // No base is set: the copy runs on the model's own engine.
        $copy = $this->agents->saveForWorkspace($owner, $shared, ['copy_of' => $model['id'], 'model' => 'gpt-agent', 'name' => 'Mon rédacteur',
            'instructions' => 'Mes règles à moi.', 'gestures' => ['folder_notify'], 'automation' => ['enabled' => true, 'max_credits' => 5000]], 'copy');
        self::assertSame('', $copy['template_id']);
        self::assertSame($model['id'], $copy['copied_from']);
        self::assertSame($model['environment'], $copy['environment']);
        // The instructions and the cap are the owner's now, the model's ceiling gone (Yves, 14/11).
        self::assertSame('Mes règles à moi.', $copy['instructions']);
        self::assertEquals(5000, $copy['automation']['max_credits']);
        self::assertSame(\AgentWork\Application\MissionGestures::NAMES, $copy['gestures']);
        // Changed later, it keeps its engine.
        $changed = $this->agents->saveForWorkspace($owner, $shared, ['model' => 'gpt-agent', 'name' => 'Rédacteur 2', 'instructions' => 'Autre.', 'revision' => $copy['revision']], 'copy-2', $copy['id']);
        self::assertSame($model['environment'], $changed['environment']);
        self::assertSame($model['id'], $changed['copied_from']);
    }

    public function testThePlanSaysHowManyAgentsAnOwnerMakes(): void
    {
        $config = static fn (array $data): ?int => (new \Billing\Domain\ValueObjects\PlanConfig($data))->ownedAgents;

        // A plan kept before the setting allows none; an empty field means no limit.
        self::assertSame(0, $config([]));
        self::assertSame(3, $config(['owned_agents' => '3']));
        self::assertSame(0, $config(['owned_agents' => -2]));
        self::assertNull($config(['owned_agents' => null]));
        self::assertNull($config(['owned_agents' => '']));
        self::assertSame(3, (new \Billing\Domain\ValueObjects\PlanConfig(['owned_agents' => 3]))->jsonSerialize()['owned_agents']);
        // Without a plan, none.
        self::assertSame(0, AgentDefinitions::cap($this->workspace));
    }

    public function testNonAdministratorCannotManageAgents(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $this->expectExceptionMessage('platform_administrator_required');
        $this->agents->all($user);
    }

    /** Admin roles, lot 4: admin.agents.view reads the Agents, only admin.agents.manage changes them. */
    public function testARoleThatViewsTheAgentsReadsThemWithoutChangingThem(): void
    {
        [$reader] = Fixtures::userAndWorkspace();
        $reader->setAdminRole(new AdminRoleEntity('Lecture seule', null, [AdminPermission::AGENTS_VIEW]));
        [$support] = Fixtures::userAndWorkspace();
        $support->setAdminRole(new AdminRoleEntity('Support', null, [AdminPermission::USERS_MANAGE]));
        $resources = new AgentManagedResources($this->store);

        self::assertSame([], $this->agents->all($reader));
        self::assertSame([], $resources->all($reader));
        foreach ([
            fn () => $this->agents->save($reader, ['name' => 'Refusé'], 'reader-save'),
            fn () => $this->agents->all($support),
            fn () => $resources->all($support),
        ] as $refused) {
            try {
                $refused();
                self::fail('the role went beyond its rights on the Agents');
            } catch (MissionException $error) {
                self::assertSame('platform_administrator_required', $error->reason);
            }
        }
    }
}
