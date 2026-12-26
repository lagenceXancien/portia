<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Anthropic\ManagedAgentsClient;
use AgentWork\Infrastructure\Anthropic\Profile;
use AgentWork\Infrastructure\Anthropic\SessionConfiguration;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
final class MissionAdministration
{
    /** `agent_work_record.kind` est limité à 24 caractères. */
    private const PROFILE_CHECK = 'agent_profile_check';

    public function __construct(private MissionStore $store, private RuntimeProfile $profile, private AgentsClient $client, private MissionFinancialReconciliation $financial, private MissionCreditCorrections $corrections, private RuntimeComponents $components,
        private ?\Doctrine\ORM\EntityManagerInterface $em = null, private ?\Psr\Cache\CacheItemPoolInterface $cache = null, private ?\AgentWork\Infrastructure\Anthropic\ManagedAgentsClient $claude = null,
        private ?AgentSkills $skills = null) {}
    public function publishProfile(UserEntity $user, array $input, string $key): array
    {
        $this->administrator($user);
        if (!is_array($input['profile'] ?? null)) { throw new MissionException('invalid_runtime_profile', 422); }
        $model = (string) ($input['model'] ?? '');
        $p = $this->withComponents($input['profile']);
        $fingerprint = RuntimeProfile::combination($model, $p);
        if (($input['combination_fingerprint'] ?? '') !== $fingerprint) { throw new MissionException('profile_combination_review_required', 422); }
        $verification = $this->profileVerification($fingerprint, (string) ($input['verification_id'] ?? ''));
        if (($verification['status'] ?? '') !== 'passed') { throw new MissionException('profile_verification_required', 422); }
        // The verification record already contains an actual provider session
        // acceptance. Keep the proof on the exact configuration that was sent.
        $p['qualification'] = ['kind' => 'real', 'passed' => true, 'fingerprint' => $fingerprint,
            'evidence' => (string) ($verification['payload']['evidence'] ?? 'provider_configuration')];
        (new RuntimeProfile(['models' => [$model => $p]]))->model($model);
        foreach ($p['capabilities'] ?? [] as $capability => $enabled) {
            if ($enabled === true && empty($p['capability_evidence'][$capability])) { throw new MissionException('capability_evidence_required:' . $capability, 422); }
        }
        $payload = ['model' => $model, 'profile' => $p, 'evidence' => $p['qualification']['evidence'],
            'fingerprint' => MissionStore::fingerprint($p), 'combination_fingerprint' => $fingerprint];
        // Un second clic sur « Publier » (nouvelle clé) republiait la même
        // capacité : deux entrées identiques dans la liste. Seule la version en
        // vigueur (la première publiée pour ce modèle, comme RuntimeProfile::model)
        // est rendue telle quelle : republier une ancienne définition doit la
        // remettre en vigueur, pas renvoyer l'ancienne ligne (vu le 17/09).
        foreach ($this->store->all('runtime_profile', 'platform') as $published) {
            if ($published['status'] !== 'published' || ($published['payload']['model'] ?? '') !== $model) { continue; }
            if (($published['payload']['fingerprint'] ?? '') === $payload['fingerprint']) { return $published; }
            break;
        }
        $row = $this->store->create('runtime_profile', 'platform', (string) $user->getId(), (string) $user->getId() . ':' . $key, $payload, status: 'published');
        if ($row['payload']['fingerprint'] !== $payload['fingerprint']) { throw new MissionException('idempotency_payload_mismatch'); }
        return $row;
    }
    /** Verifies that the provider accepts a disposable session configuration. */
    public function verifyProfile(UserEntity $user, array $input, string $key): array
    {
        $this->administrator($user);
        if (!is_array($input['profile'] ?? null) || trim((string) ($input['model'] ?? '')) === '') { throw new MissionException('invalid_runtime_profile', 422); }
        $model = trim((string) $input['model']);
        $profile = $this->withComponents($input['profile']);
        $fingerprint = RuntimeProfile::combination($model, $profile);
        $requestFingerprint = MissionStore::fingerprint(['model' => $model, 'profile' => $profile]);
        $existing = $this->store->byKey(self::PROFILE_CHECK, 'platform', (string) $user->getId() . ':' . $key);
        if ($existing) {
            if (($existing['payload']['request_fingerprint'] ?? '') !== $requestFingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
            return ($existing['payload']['result'] ?? []) + ['verification_id' => $existing['id']];
        }

        $provider = \AgentWork\Domain\Provider::profile($profile);
        $providerDetail = null;
        try {
            $validation = $profile;
            $validation['qualification'] = ['kind' => 'real', 'passed' => true, 'fingerprint' => $fingerprint, 'evidence' => 'validation'];
            (new RuntimeProfile(['models' => [$model => $validation]]))->model($model);
            $this->providerAccepts($model, $profile, $key);
            $result = ['status' => 'available', 'scope' => 'provider_configuration', 'fingerprint' => $fingerprint,
                'message' => __('The provider accepted a verification session with this model, its tools and its environment.')];
            $recordStatus = 'passed';
        } catch (\Throwable $error) {
            $reason = $error instanceof MissionException ? $error->reason : 'provider_unavailable';
            $result = ['status' => 'blocked', 'fingerprint' => $fingerprint, 'reason' => $reason,
                'message' => $this->verificationMessage($reason)];
            // The provider detail remains in the durable check record for
            // operations. The UI receives a stable, non-technical action.
            $providerDetail = $error instanceof MissionException ? $error->detail : null;
            $recordStatus = 'blocked';
        }
        $record = $this->store->create(self::PROFILE_CHECK, 'platform', (string) $user->getId(), (string) $user->getId() . ':' . $key,
            ['request_fingerprint' => $requestFingerprint, 'fingerprint' => $fingerprint, 'model' => $model, 'provider' => $provider,
                'evidence' => 'provider_configuration:' . $provider . ':' . $model, 'provider_detail' => $providerDetail, 'result' => $result], status: $recordStatus);
        return $result + ['verification_id' => $record['id']];
    }
    /**
     * The engine opens a throwaway session with exactly this profile (model, tools,
     * environment, skills, team), then it is deleted. Throws when the engine refuses.
     */
    public function providerAccepts(string $model, array $profile, string $key): void
    {
        if (\AgentWork\Domain\Provider::profile($profile) === \AgentWork\Domain\Provider::ANTHROPIC) {
            if (!$this->claude) { throw new MissionException('provider_adapter_unavailable', 503); }
            $this->claude->request('GET', '/models/' . $this->providerModelId($model));
            $this->verifyClaude($model, $profile, $key);
            return;
        }
        $session = $this->client->createSession([
            'agent' => ['model' => $model, 'instructions' => 'Vérification Avatawork : ne réalisez aucune action.', 'tools' => $this->verificationTools($profile)]
                + (!empty($profile['multi_agent']['enabled']) ? ['multi_agent' => $profile['multi_agent']] : []),
            'environment' => $this->skills && !empty($profile['environment']['skills']) ? $this->skills->sandboxEnvironment($profile['environment']) : ($profile['environment'] ?? ['type' => 'none']),
        ], 'profile-check-' . $key, 'platform');
        $sessionId = (string) ($session['id'] ?? '');
        if ($sessionId === '') { throw new MissionException('provider_execution_check_failed', 502); }
        try { $this->client->request('DELETE', '/agents/sessions/' . $this->client->id($sessionId)); }
        catch (\Throwable) { /* the disposable session expires remotely; its creation was still confirmed */ }
    }
    public function previewProfile(UserEntity $user, array $input): array
    {
        $this->administrator($user);
        if (!is_array($input['profile'] ?? null) || empty($input['model'])) { throw new MissionException('invalid_runtime_profile', 422); }
        $profile = $this->withComponents($input['profile']);
        return ['combination_fingerprint' => RuntimeProfile::combination($input['model'], $profile),
            'components_fingerprint' => $profile['components_fingerprint'], 'components' => $profile['components']];
    }
    public function overview(UserEntity $user, bool $refreshProviders = false): array
    {
        $this->administrator($user, AdminPermission::AGENTS_VIEW); $missions = []; $counts = [];
        // Les modèles publiables sont ceux que le projet OpenAI des agents
        // expose réellement (`GET /models`), pas ceux du carnet du chat : les
        // deux ateliers ont chacun leur clé, leur projet et leurs tarifs.
        $providerModels = $this->providerModels($refreshProviders);
        ['choices' => $modelChoices, 'error' => $modelChoicesError] = $providerModels;
        $workspaceChoices = []; $offerChoices = [];
        if ($this->em) {
            foreach ($this->em->getRepository(\Workspace\Domain\Entities\WorkspaceEntity::class)->findBy([], ['id.value' => 'DESC'], 500) as $workspace) { $workspaceChoices[] = ['id' => (string) $workspace->getId(), 'label' => $workspace->getName()->value]; }
            foreach ($this->em->getRepository(\Billing\Domain\Entities\PlanEntity::class)->findBy([], ['id.value' => 'DESC'], 500) as $offer) { $offerChoices[] = ['id' => (string) $offer->getId(), 'label' => $offer->getTitle()->value]; }
        }
        foreach ($this->profile->get('workspace_ids', []) as $ws) {
            foreach ([...iterator_to_array($this->store->all('mission', $ws), false), ...iterator_to_array($this->store->all('accounting', $ws), false)] as $mission) {
                $counts[$mission['status']] = ($counts[$mission['status']] ?? 0) + 1;
                $payload = is_array($mission['payload'] ?? null) ? $mission['payload'] : [];
                $configuration = is_array($payload['configuration'] ?? null) ? $payload['configuration'] : [];
                $profile = is_array($configuration['profile'] ?? null) ? $configuration['profile'] : [];
                $model = (string) ($configuration['model'] ?? $payload['model'] ?? '');
                $provider = \AgentWork\Domain\Provider::profile($profile + ['provider' => $configuration['provider'] ?? \AgentWork\Domain\Provider::OPENAI]);
                $definition = is_array($configuration['definition'] ?? null) ? $configuration['definition'] : [];
                $agent = trim((string) ($configuration['agent_label'] ?? $definition['name'] ?? $configuration['title'] ?? $profile['label'] ?? ''));
                $missionLabel = trim((string) ($payload['label'] ?? $payload['title'] ?? $configuration['name'] ?? ''));
                $charged = $payload['charged_credits'] ?? $payload['settled_customer_credits'] ?? null;
                $cost = $charged ?? $payload['current_provider_credits'] ?? $payload['observed_credits'] ?? null;
                $costState = $charged !== null ? 'settled' : (($payload['current_provider_credits'] ?? null) !== null ? 'estimated' : (($payload['observed_credits'] ?? null) !== null ? 'observed' : 'unknown'));

                $missions[] = [
                    'id' => $mission['id'],
                    'workspace_id' => $ws,
                    'status' => $mission['status'],
                    'financial_status' => $payload['financial_status'] ?? 'unknown',
                    'cleanup_status' => $payload['cleanup_status'] ?? 'retained',
                    'error' => $payload['error'] ?? null,
                    'mission_label' => $missionLabel !== '' ? $missionLabel : ($agent !== '' ? __('Mission by :agent', [':agent' => $agent]) : __('Untitled mission')),
                    'agent_label' => $agent !== '' ? $agent : __('No agent specified'),
                    'provider_label' => $provider === \AgentWork\Domain\Provider::ANTHROPIC ? 'Claude' : 'OpenAI',
                    'model_label' => $model !== '' ? $model : __('No model specified'),
                    'cost_credits' => is_numeric($cost) ? (float) $cost : null,
                    'cost_state' => $costState,
                    'updated_at' => $mission['updated_at'],
                    'actions' => [
                        'cancel' => $mission['kind'] === 'mission' && in_array($mission['status'], ['queued', 'pending', 'running', 'active'], true),
                        'cleanup' => $mission['kind'] === 'mission' && ($payload['cleanup_status'] ?? 'retained') !== 'done',
                        'cost' => $mission['kind'] === 'mission' && $charged === null,
                    ],
                ];
            }
        }
        usort($missions, static fn (array $left, array $right): int => $right['updated_at'] <=> $left['updated_at']);
        $missions = array_slice($missions, 0, 100);
        $profiles = array_map(function (array $row): array {
            $profile = $row['payload']['profile'] ?? [];
            $fingerprint = (string) ($row['payload']['combination_fingerprint'] ?? RuntimeProfile::combination((string) ($row['payload']['model'] ?? ''), $profile));
            $verification = $this->profileVerification($fingerprint);
            return ['id' => $row['id'], 'status' => $row['status'], 'payload' => ['model' => $row['payload']['model'] ?? '', 'fingerprint' => $fingerprint,
                'label' => $profile['label'] ?? null, 'provider' => is_array($profile) ? \AgentWork\Domain\Provider::profile($profile) : \AgentWork\Domain\Provider::OPENAI,
                'verification' => $verification ? ($verification['payload']['result'] ?? null) : null]];
        }, iterator_to_array($this->store->all('runtime_profile', 'platform'), false));
        return ['missions' => $missions, 'counts' => $counts, 'profiles' => $profiles, 'components' => $this->components->visible($user),
            // Every administration screen consumes this same lightweight
            // connection state. Never ask a second client instance to infer
            // whether a secret was loaded.
            'provider_connections' => [
                \AgentWork\Domain\Provider::OPENAI => ['configured' => $this->client->configured()],
                \AgentWork\Domain\Provider::ANTHROPIC => ['configured' => $this->claude?->configured() ?? false],
            ],
            'provider_errors' => $providerModels['provider_errors'] ?? [], 'model_choices' => $modelChoices, 'model_choices_error' => $modelChoicesError, 'workspace_choices' => $workspaceChoices, 'offer_choices' => $offerChoices,
            'incidents' => array_map(fn ($row) => ['id' => $row['id'], 'status' => $row['status'], 'metric' => $row['payload']['metric'] ?? null,
                'value' => $row['payload']['value'] ?? null, 'threshold' => $row['payload']['threshold'] ?? null,
                'operator_path' => $row['payload']['operator_path'] ?? null, 'sampled_at' => $row['payload']['sampled_at'] ?? null],
                iterator_to_array($this->store->all('incident', 'platform'), false)),
            'unavailable_models' => $this->profile->unavailableModels(), 'qualification' => $this->profile->get('qualification', []), 'stage' => $this->profile->get('stage', 'disabled')];
    }
    /**
     * La liste réelle du projet, en cache une heure : une lecture gratuite,
     * mais pas à chaque affichage de l'écran. Sans clé ou sans réponse, la
     * liste est vide et la raison est dite ; rien n'est deviné à la place.
     *
     * @return array{choices: list<array{id: string, label: string}>, error: ?string}
     */
    private function providerModels(bool $refresh = false): array
    {
        $item = $this->cache?->getItem('agent_work.provider_models_v3');
        if (!$refresh && $item?->isHit() && is_array($cached = $item->get()) && json_encode($cached) !== false) { return $cached; }
        try {
            $ids = [];
            foreach ($this->client->request('GET', '/models')['data'] ?? [] as $model) {
                $id = (string) ($model['id'] ?? '');
                // Les modèles de texte que l'Agents API peut piloter ; pas les
                // embeddings, les images, l'audio ni les variantes datées.
                if (preg_match('/^(gpt-\d|o\d)/', $id) && !preg_match('/-\d{4}-\d{2}-\d{2}$|embedding|realtime|audio|transcribe|tts|image|search-api|deep-research|instruct/', $id)) { $ids[] = $id; }
            }
            sort($ids, SORT_NATURAL);
            $result = ['choices' => array_map(fn ($id) => ['id' => $id, 'label' => 'OpenAI · ' . $id, 'provider' => 'openai_agents'], $ids), 'error' => null];
        } catch (MissionException $error) {
            $result = ['choices' => [], 'error' => $error->reason];
        }
        $result['provider_errors'] = ['openai_agents' => $result['error']];
        if ($this->claude) {
            try {
                foreach ($this->claude->pages('/models') as $model) {
                    $result['choices'][] = ['id' => $model['id'], 'label' => 'Claude · ' . ($model['display_name'] ?? $model['id']), 'provider' => 'anthropic_managed_agents'];
                }
                $result['provider_errors']['anthropic_managed_agents'] = null;
            } catch (\Throwable $e) { $result['provider_errors']['anthropic_managed_agents'] = $e instanceof MissionException ? $e->reason : 'anthropic_unavailable'; }
        }
        $hasProviderError = array_filter($result['provider_errors'] ?? [], static fn ($error) => $error !== null && $error !== '');
        if ($item) { $item->set($result)->expiresAfter($hasProviderError ? 10 : 3600); $this->cache->save($item); }
        return $result;
    }
    private function profileVerification(string $fingerprint, string $id = ''): ?array
    {
        if ($id !== '') {
            try {
                $row = $this->store->get($id, 'platform');
                if ($row['kind'] === self::PROFILE_CHECK && ($row['payload']['fingerprint'] ?? '') === $fingerprint) { return $row; }
            } catch (MissionException) { return null; }
            return null;
        }
        foreach ($this->store->all(self::PROFILE_CHECK, 'platform') as $row) {
            if (($row['payload']['fingerprint'] ?? '') === $fingerprint) { return $row; }
        }
        return null;
    }
    private function verificationMessage(string $reason): string
    {
        return match (true) {
            in_array($reason, ['agents_api_key_missing', 'anthropic_api_key_missing'], true) => __('The engine key is missing. Add it in the integrations.'),
            str_ends_with($reason, '_http_401'), str_ends_with($reason, '_http_403') => __('The key was rejected or doesn’t give access to this model.'),
            str_ends_with($reason, '_http_404') => __('This model is no longer available from the provider.'),
            str_ends_with($reason, '_http_409') => __('The provider is still preparing this session. Wait a moment, then run the verification again.'),
            str_ends_with($reason, '_http_400'), str_ends_with($reason, '_http_422') => __('The provider rejects part of this configuration. Check the model, environment and capabilities.'),
            $reason === 'provider_execution_check_required' => __('Claude access is confirmed, but its verification session still needs to be prepared in its environment.'),
            str_contains($reason, 'missing_tariff') => __('This model’s rates must be filled in before verification.'),
            str_contains($reason, 'invalid_'), str_contains($reason, 'missing_tool_') => __('Some of this model’s settings need to be fixed before verification.'),
            default => __('The model can’t be verified right now. Try again after checking the connection.'),
        };
    }
    /**
     * The disposable session must carry the same provider-facing tool contract
     * as a mission.  It never sends an event, so none of these functions can
     * perform a business action during verification.
     *
     * @return list<array<string,mixed>>
     */
    /**
     * Comme pour OpenAI : un agent, un environnement et une session jetables,
     * sans aucun message. Claude contrôle le modèle, les outils et
     * l'environnement ; tout est effacé ensuite, même en cas de refus.
     */
    private function verifyClaude(string $model, array $profile, string $key): void
    {
        $tools = array_values(array_filter($profile['native_tools'] ?? [], 'is_array'));
        // Les actions Avatawork partent en outils « custom » quand aucune
        // passerelle MCP n'est configurée : c'est ce que la vérification contrôle.
        foreach ($this->verificationTools(['tools' => $profile['tools'] ?? []]) as $tool) {
            $tools[] = ['type' => 'custom', 'name' => $tool['name'], 'description' => $tool['description'], 'input_schema' => $tool['parameters']];
        }
        $name = 'avatawork-verification-' . substr(hash('sha256', $key), 0, 16);
        $created = [];
        try {
            // The team as SessionConfiguration builds it: specialists are agents of their own.
            $roster = [];
            foreach ($profile['anthropic']['agents'] ?? [] as $i => $spec) {
                if ($spec['type'] === 'self') { $roster[] = ['type' => 'self']; continue; }
                if ($spec['type'] === 'advisor') {
                    continue;
                }
                // Like a mission (SessionConfiguration): the coordinator's engine tools, and only the actions given to it.
                // Without them a specialist that carries skills is refused, since skills need the `read` tool (t20, 29/09).
                $specialistTools = [...array_values(array_filter($profile['native_tools'] ?? [], 'is_array')),
                    ...array_values(array_filter($tools, fn ($tool) => ($tool['type'] ?? '') === 'custom' && in_array($tool['name'], $spec['tools'] ?? [], true)))];
                $specialist = $this->claude->request('POST', '/agents', ['name' => $name . '-' . $i, 'model' => ['id' => $this->providerModelId($spec['model'])] + ($spec['model_options'] ?? []),
                    'system' => 'Vérification Avatawork : ne réalisez aucune action.', 'skills' => $spec['skills'] ?? [], 'tools' => $specialistTools]);
                $created[] = '/agents/' . \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::id((string) ($specialist['id'] ?? ''));
                $roster[] = ['type' => 'agent', 'id' => $specialist['id'], 'version' => $specialist['version'] ?? null];
            }
            $advisor = Profile::advisor($profile['anthropic']['agents'] ?? [], $model);
            $agent = $this->claude->request('POST', '/agents', ['name' => $name,
                'model' => ['id' => $this->providerModelId($model)] + ($profile['anthropic']['model_options'] ?? []),
                'system' => 'Vérification Avatawork : ne réalisez aucune action.', 'tools' => $tools, 'skills' => $profile['anthropic']['skills'] ?? []]
                + SessionConfiguration::team($roster, $advisor === null ? null : $this->providerModelId($advisor)));
            $created[] = '/agents/' . \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::id((string) ($agent['id'] ?? ''));
            $environment = $profile['environment'] ?? [];
            if (isset($environment['environment_id'])) {
                $environmentId = \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::id((string) $environment['environment_id']);
            } else {
                $place = $this->claude->request('POST', '/environments', [
                    'name' => $name,
                    'config' => ($environment['config'] ?? [])
                        + ['type' => 'cloud', 'networking' => Profile::networking($profile)],
                ]);
                $environmentId = ManagedAgentsClient::id((string) ($place['id'] ?? ''));
                $created[] = '/environments/' . $environmentId;
            }
            $session = $this->claude->request('POST', '/sessions', ['agent' => ['type' => 'agent', 'id' => $agent['id'], 'version' => $agent['version'] ?? null],
                'environment_id' => $environmentId, 'metadata' => ['avatawork_verification' => $name]]);
            if (empty($session['id'])) { throw new MissionException('provider_execution_check_failed', 502); }
            array_unshift($created, '/sessions/' . \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::id((string) $session['id']));
        } finally {
            // Session, puis agent, puis environnement : ce qui a été créé est effacé.
            // Un agent Claude ne se supprime pas, il s'archive (vu le 22/09).
            foreach ($created as $path) {
                try { str_starts_with($path, '/agents/') ? $this->claude->request('POST', $path . '/archive') : $this->claude->request('DELETE', $path); }
                catch (\Throwable) { /* ressource jetable ; sa création a été confirmée */ }
            }
        }
    }
    private function verificationTools(array $profile): array
    {
        $tools = array_values(array_filter($profile['native_tools'] ?? [], 'is_array'));
        foreach ($profile['tools'] ?? [] as $name => $tool) {
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $name)
                || !is_array($tool) || !is_array($tool['parameters'] ?? null)) {
                throw new MissionException('invalid_provider_tool_configuration', 422);
            }
            $tools[] = ['type' => 'function', 'name' => $name,
                'description' => mb_substr((string) ($tool['description'] ?? $tool['label'] ?? $name), 0, 1000),
                'parameters' => $tool['parameters']];
        }
        return $tools;
    }
    private function providerModelId(string $model): string
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,256}$/D', $model)) { throw new MissionException('invalid_provider_id', 422); }
        return $model;
    }
    public function operate(UserEntity $user, array $input, string $key): array
    {
        $this->administrator($user);
        $mission = $this->store->get((string) ($input['mission_id'] ?? ''));
        if (!in_array($mission['kind'], ['mission', 'accounting'], true)) { throw new MissionException('mission_not_found', 404); }
        if ($mission['kind'] === 'accounting' && !in_array($input['action'] ?? '', ['cost_after_cleanup', 'accounting_operation', 'credit_correction'], true)) { throw new MissionException('accounting_archive_read_only', 409); }
        $command = $this->store->create('operator_command', $mission['workspace_id'], (string) $user->getId(), (string) $user->getId() . ':' . $key, ['fingerprint' => MissionStore::fingerprint($input)], $mission['id']);
        if ($command['payload']['fingerprint'] !== MissionStore::fingerprint($input)) { throw new MissionException('idempotency_payload_mismatch'); }
        if ($command['status'] === 'done') { return ['status' => 'accepted']; }
        switch ($input['action'] ?? '') {
            case 'credit_correction':
                $this->corrections->record($mission, $input, (string) $user->getId(), $key);
                break;
            case 'accounting_operation':
                if ($mission['kind'] !== 'accounting' || !is_numeric($input['credits'] ?? null) || !is_finite((float) $input['credits']) || $input['credits'] < 0 || trim((string) ($input['evidence'] ?? '')) === '') { throw new MissionException('cost_evidence_required', 422); }
                return $this->store->transaction(function () use ($mission, $input, $command) {
                    $mission = $this->store->get($mission['id']); $found = false;
                    foreach ($mission['payload']['operations'] as &$op) {
                        if ($op['id'] !== ($input['operation_id'] ?? '')) continue;
                        if (!in_array($op['status'], ['done', 'failed'], true) || $op['credits'] !== null) { throw new MissionException('operation_already_resolved', 409); }
                        $op['credits'] = (float) $input['credits']; $op['evidence'] = mb_substr($input['evidence'], 0, 1000); $found = true;
                    }
                    unset($op); if (!$found) { throw new MissionException('operation_not_found', 404); }
                    $this->store->save($mission); $command['status'] = 'done'; $this->store->save($command); return ['status' => 'accepted'];
                });
            case 'provider_file':
                $file = $this->store->get((string) ($input['provider_file_id'] ?? ''), $mission['workspace_id']);
                $candidateId = (string) ($input['candidate_id'] ?? '');
                if ($file['kind'] !== 'provider_file' || $file['parent_id'] !== $mission['id'] || $file['status'] !== 'reconciliation'
                    || trim((string) ($input['evidence'] ?? '')) === '' || !in_array($candidateId, array_column($file['payload']['candidates'] ?? [], 'id'), true)) {
                    throw new MissionException('provider_file_reconciliation_required', 422);
                }
                $file['payload']['file_id'] = $candidateId;
                $file['payload']['reconciled_by'] = (string) $user->getId();
                $file['payload']['reconciliation_evidence'] = mb_substr(trim((string) $input['evidence']), 0, 1000);
                $file['payload']['reconciled_at'] = time();
                unset($file['payload']['candidates']);
                $file['status'] = 'done'; $this->store->save($file);
                foreach ($this->store->all('run', $mission['workspace_id'], $mission['id']) as $run) { $run['status'] = 'active'; $run['next_at'] = 0; $this->store->save($run); }
                break;
            case 'notification':
                $notification = $this->store->get((string) ($input['notification_id'] ?? ''), $mission['workspace_id']);
                $outcome = (string) ($input['outcome'] ?? '');
                if ($notification['kind'] !== 'notification' || $notification['parent_id'] !== $mission['id']
                    || $notification['status'] !== 'reconciliation' || !in_array($outcome, ['delivered', 'retry', 'cancelled'], true)
                    || trim((string) ($input['evidence'] ?? '')) === '') { throw new MissionException('notification_reconciliation_required', 422); }
                $notification['payload']['reconciled_by'] = (string) $user->getId();
                $notification['payload']['reconciliation_evidence'] = mb_substr(trim((string) $input['evidence']), 0, 1000);
                $notification['payload']['reconciled_at'] = time(); unset($notification['payload']['error']);
                $notification['status'] = match ($outcome) { 'delivered' => 'done', 'retry' => 'pending', default => 'cancelled' };
                if ($outcome === 'retry') { $notification['next_at'] = 0; }
                $this->store->save($notification);
                break;
            case 'source_origin':
                $review = $this->store->get((string) ($input['review_id'] ?? ''), $mission['workspace_id']);
                if ($review['kind'] !== 'source_review' || $review['parent_id'] !== $mission['id'] || !in_array($input['origin'] ?? '', ['mission', 'external'], true) || trim((string) ($input['evidence'] ?? '')) === '') { throw new MissionException('source_origin_evidence_required', 422); }
                $review['status'] = 'done'; $review['payload']['origin'] = $input['origin']; $review['payload']['evidence'] = mb_substr($input['evidence'], 0, 1000); $this->store->save($review); break;
            case 'operation':
                $operation = $this->store->get((string) ($input['operation_id'] ?? ''), $mission['workspace_id']);
                if ($operation['parent_id'] !== $mission['id']) { throw new MissionException('operation_not_found', 404); }
                if (!is_array($input['result'] ?? null)) { throw new MissionException('operation_result_required', 422); }
                (new OperationReconciliation($this->store))->record($operation, (string) ($input['outcome'] ?? ''), $input['result'], (string) ($input['evidence'] ?? ''), (string) $user->getId(), $key);
                break;
            case 'cost_after_cleanup':
                if (!is_numeric($input['provider_credits'] ?? null)) { throw new MissionException('cost_evidence_required', 422); }
                return $this->store->transaction(function () use ($mission, $input, $command) {
                    $this->financial->afterCleanup($mission, (float) $input['provider_credits'], (string) ($input['evidence'] ?? ''));
                    $command['status'] = 'done'; $this->store->save($command);
                    return ['status' => 'accepted'];
                });
            case 'cancel': $mission['payload']['cancel_requested'] = true; $this->store->save($mission, 'mission.operator_stop'); break;
            case 'cleanup':
                $mission['payload']['delete_requested'] = true; $mission['payload']['cancel_requested'] = true; $this->store->save($mission);
                $job = $this->store->create('cleanup', $mission['workspace_id'], $mission['owner_id'], $mission['id'], [], $mission['id']); $job['status'] = 'pending'; $job['next_at'] = 0; $this->store->save($job); break;
            case 'cost':
                $value = $input['native_credits'] ?? null;
                if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || empty($input['evidence']) || $mission['payload']['charged_credits'] !== null) { throw new MissionException('cost_evidence_required', 422); }
                $mission = ProviderCostReconciliation::record($mission, (float) $value, (string) $input['evidence'], (string) $user->getId()); $this->store->save($mission, 'mission.cost_reconciled');
                foreach ($this->store->all('run', $mission['workspace_id'], $mission['id']) as $run) { $run['status'] = 'active'; $run['next_at'] = 0; $this->store->save($run); } break;
            default: throw new MissionException('unsupported_operator_action', 422);
        }
        $command['status'] = 'done'; $this->store->save($command); return ['status' => 'accepted'];
    }
    public function inspect(UserEntity $user, string $id): array
    {
        $this->administrator($user, AdminPermission::AGENTS_VIEW); $mission = $this->store->get($id);
        if (!in_array($mission['kind'], ['mission', 'accounting'], true)) { throw new MissionException('mission_not_found', 404); }
        $operations = $mission['payload']['operations'] ?? [];
        foreach ($this->store->all('operation', $mission['workspace_id'], $id) as $op) {
            $operations[] = ['id' => $op['id'], 'status' => $op['status'], 'credits' => $op['payload']['result']['credits'] ?? null,
                    // Rapprocher sans savoir quelle action ni pourquoi elle est incertaine, c'était signer à l'aveugle.
                    'name' => $op['payload']['name'] ?? null, 'error' => $op['payload']['error'] ?? null, 'error_detail' => $op['payload']['error_detail'] ?? null];
        }
        $attempts = $mission['kind'] === 'accounting' ? ($mission['payload']['attempts'] ?? []) : [];
        foreach ($this->store->all('attempt', $mission['workspace_id'], $id) as $attempt) {
            $attempts[] = ['id' => $attempt['id'], 'number' => $attempt['payload']['number'] ?? null, 'status' => $attempt['status'], 'provider_credits' => $attempt['payload']['provider_credits'] ?? null];
        }
        return ['kind' => $mission['kind'], 'operations' => $operations, 'attempts' => $attempts,
            'provider_files' => array_map(fn ($row) => ['id' => $row['id'], 'status' => $row['status'], 'name' => $row['payload']['name'] ?? null,
                'reason' => $row['payload']['reconciliation_reason'] ?? null, 'candidates' => $row['payload']['candidates'] ?? []],
                iterator_to_array($this->store->all('provider_file', $mission['workspace_id'], $id), false)),
            'notifications' => array_map(fn ($row) => ['id' => $row['id'], 'status' => $row['status'],
                'message_id' => $row['payload']['message_id'] ?? null, 'reason' => $row['payload']['error'] ?? null,
                'request_key' => $row['payload']['request_key'] ?? null], iterator_to_array($this->store->all('notification', $mission['workspace_id'], $id), false)),
            'vaults' => array_map(fn ($row) => ['id' => $row['id'], 'status' => $row['status'], 'attempt_id' => $row['payload']['attempt_id'] ?? null,
                'rotated_at' => $row['payload']['rotated_at'] ?? null, 'reason' => $row['payload']['reconciliation_reason'] ?? null,
                'creation_candidates' => $row['payload']['creation_candidates'] ?? [], 'credential_candidates' => $row['payload']['credential_candidates'] ?? []],
                iterator_to_array($this->store->all('vault', $mission['workspace_id'], $id), false)),
            'vault_operations' => array_map(fn ($row) => ['id' => $row['id'], 'status' => $row['status'], 'operation' => $row['payload']['operation'], 'error' => $row['payload']['error'] ?? null], iterator_to_array($this->store->all('vault_operation', $mission['workspace_id'], $id), false)),
            'settled_customer_credits' => $mission['payload']['charged_credits'] ?? null,
            'last_correction_id' => $mission['payload']['last_correction_id'] ?? null,
            'corrections' => array_map(fn ($row) => ['id' => $row['id'], 'created_at' => $row['created_at']] + $row['payload'], iterator_to_array($this->store->all('credit_correction', $mission['workspace_id'], $id), false)),
            'source_reviews' => array_map(fn ($row) => ['id' => $row['id'], 'status' => $row['status'], 'reason' => $row['payload']['reason']], iterator_to_array($this->store->all('source_review', $mission['workspace_id'], $id), false))];
    }
    /**
     * Ce qu'on reprend d'un agent de la console OpenAI ou Claude pour préremplir
     * un nouvel Agent : son nom, ses consignes, son modèle. Jamais ses outils ni
     * ses accès, qui se choisissent dans /admin/agents.
     *
     * @return array{name:string,instructions:string,model:string}
     */
    public function import(UserEntity $user, string $remoteId, string $provider = \AgentWork\Domain\Provider::OPENAI): array
    {
        $this->administrator($user);
        if ($provider === \AgentWork\Domain\Provider::ANTHROPIC) {
            if (!$this->claude) { throw new MissionException('provider_adapter_unavailable'); }
            $remote = $this->claude->request('GET', '/agents/' . \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient::id($remoteId));
            $model = is_array($remote['model'] ?? null) ? ($remote['model']['id'] ?? '') : ($remote['model'] ?? '');
            return ['name' => (string) ($remote['name'] ?? __('Imported agent')), 'instructions' => (string) ($remote['system'] ?? ''), 'model' => (string) $model];
        }
        $remote = $this->client->request('GET', '/agents/' . $this->client->id($remoteId));
        return ['name' => (string) ($remote['name'] ?? __('Imported agent')), 'instructions' => (string) ($remote['instructions'] ?? ''), 'model' => (string) ($remote['model'] ?? '')];
    }
    private function withComponents(array $profile): array
    {
        $references = $profile['component_refs'] ?? [];
        if (!is_array($references)) { throw new MissionException('invalid_runtime_component_reference', 422); }
        $profile['components'] = $this->components->resolve($references);
        $profile = $this->components->apply($profile, $profile['components']);
        $profile['components_fingerprint'] = MissionStore::fingerprint($profile['components']);
        return $profile;
    }
    /** Reading needs admin.agents.view, changing needs admin.agents.manage (admin roles, lot 4). */
    private function administrator(UserEntity $user, AdminPermission $right = AdminPermission::AGENTS_MANAGE): void
    {
        if (!$user->canAdmin($right)) { throw new MissionException('platform_administrator_required', 403); }
    }
}
