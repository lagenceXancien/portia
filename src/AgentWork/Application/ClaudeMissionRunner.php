<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\Anthropic\{ManagedAgentsClient, SessionConfiguration, SessionProvider, Profile, Outbox, Usage, EventHistory};
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;

/** Claude event semantics remain separate from OpenAI turns. Temporal still calls one bounded tick. */
final class ClaudeMissionRunner
{
    public function __construct(private MissionStore $store, private RuntimeProfile $runtime, private MissionAccess $access,
        private ManagedAgentsClient $client, private SessionConfiguration $configuration, private SessionProvider $provider,
        private Outbox $outbox, private OperationGateway $operations, private MissionArtifacts $artifacts,
        #[\Easy\Container\Attributes\Inject(MissionBilling::class)] private MissionBillingInterface $billing, private ?\AgentWork\Infrastructure\Anthropic\DreamExecution $dreams = null, private ?AgentMemories $memories = null, private ?\AgentWork\Infrastructure\Anthropic\Connections $connections = null, private ?MissionMedia $media = null, private ?\Shared\Infrastructure\I18n\LocaleTranslator $locales = null) {}
    /** Interface text outside a request: a worker has no `__()` until LocaleTranslator installs one (no $reader: the request's language or the platform default). */
    private function text(string $english, ?\User\Domain\Entities\UserEntity $reader = null, array $values = []): string
    {
        $translate = fn (): string => strtr(function_exists('__') ? __($english) : $english, $values);
        return $this->locales ? $this->locales->within($reader?->getLanguage()->value, $translate) : $translate();
    }

    /** Who reads the work's messages; null when the account can no longer be read. */
    private function reader(array $mission): ?\User\Domain\Entities\UserEntity
    {
        try {
            return $this->access->identities($mission, false)[1];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Longest pass measured: 67 s over 3,170 (27/09); renewed before every provider call. */
    private const LEASE_SECONDS = 120;
    /** Said once, in its own session, to an Agent that handed back without its film (t25). */
    private const DELIVER = 'Tu as rendu la main sans remettre le film : des plans sont produits, mais aucun film n’a été déposé. '
        . 'Si rien ne t’en empêche, termine le montage et remets le film. Si un outil t’a été refusé, réessaie-le : le budget a pu être étendu depuis. '
        . 'S’il te faut une réponse de la personne, pose-la avec ask_user. Si tu ne peux vraiment pas finir, dis précisément ce qui bloque et ce qu’il faudrait.';
    private const REVIEW = 'Avant de rendre la main : le film remis (take_id %s) n’a pas été visionné, ou il l’a été avec des défauts et pas revu. '
        . 'Regarde-le avec review_cut. S’il reste un défaut, corrige le plan, remonte, remets le nouveau film et revois-le ; '
        . 'après deux visionnages, livre en citant ce qui reste dans la note de livraison.';
    private const REFUSED = 'The AI model’s safety rules stopped this work. What it already made is kept. '
        . 'Rephrase your request, then start again.';
    private static float $lastBeat = 0.0;

    /** Signe de vie du passage en cours, s'il tourne dans une activité Temporal ; rien ailleurs (web, tests). */
    private static function heartbeat(): void
    {
        if (microtime(true) - self::$lastBeat < 5) { return; }
        self::$lastBeat = microtime(true);
        try { \Temporal\Activity::heartbeat(null); } catch (\Throwable) {}
    }

    public function tick(string $runId): bool
    {
        // Recette 27/09 : un worker rechargé emportait son passage ; Temporal attendait 5 min pour le relancer,
        // puis le bail de 300 s le refusait encore : « attend son tour » sans personne devant. Le bail est court
        // et chaque appel au fournisseur le renouvelle en donnant signe de vie à Temporal (MissionWorkflow).
        $lease = $this->store->claim($runId, self::LEASE_SECONDS);
        if (!$lease) { return false; }
        $this->client->guard(function () use ($runId, $lease) { $this->store->renewLease($runId, $lease, self::LEASE_SECONDS); self::heartbeat(); });
        try {
            $run = $this->store->get($runId);
            if ($run['status'] === 'done') { return true; }
            $mission = (new MissionAttempts($this->store))->ensure($this->store->get($run['parent_id']));
            $prior = (new MissionAttempts($this->store))->previousCost($mission);
            if ($prior === null) { throw new MissionException('attempt_cost_reconciliation_required'); }
            $mission['payload']['budget_prior_provider_credits'] = $prior;
            // Comme MissionRunner : une panne passée, sans action incertaine, ne fige pas le travail.
            // Sinon la passerelle refuse toute action d'un travail « en vérification », à jamais (22/09).
            if ($mission['status'] === 'reconciliation' && !in_array($mission['payload']['error'] ?? '', ['usage_pending', 'attempt_cost_reconciliation_required',
                'session_creation_requires_reconciliation', 'provider_resource_creation_requires_reconciliation'], true)) {
                $uncertain = array_filter(iterator_to_array($this->store->all('operation', $mission['workspace_id'], $mission['id']), false),
                    fn ($op) => in_array($op['status'], ['executing', 'reconciliation'], true));
                if ($uncertain === []) { $mission['status'] = 'running'; unset($mission['payload']['error']); $mission = $this->store->save($mission); }
            }
            if (Provider::mission($mission) !== Provider::ANTHROPIC) { throw new MissionException('provider_mismatch'); }
            try { $this->access->audience($mission); $this->memories?->mounts($mission); $this->connections?->assertAccess($mission); if (isset($mission['payload']['configuration']['dream'])) { $this->memories?->assertDreamAccess($mission); } }
            catch (MissionException $e) {
                $mcp = str_starts_with($e->reason, 'mcp_connection_');
                if ($mcp) { $this->connections?->dropWorkspaceCredentials($mission); }
                // Comme pour la durée : un travail que Claude a fini ne rappelle plus aucun outil. Une connexion
                // coupée pendant qu'on relève ses fichiers (~15 s) le faisait passer pour arrêté (recette 27/09).
                if (!$mcp || empty($mission['payload']['claude_ended_at'])) {
                    $mission['payload']['context_revoked'] = true; $mission['payload']['error'] = $e->reason; $mission = $this->store->save($mission);
                }
            }
            $stop = !$this->runtime->enabled($mission['workspace_id']) || !empty($mission['payload']['context_revoked'])
                || !empty($mission['payload']['cancel_requested']) || !empty($mission['payload']['technical_restart_required'])
                // Un travail fini de lui-même ne dépasse plus la limite pendant qu'on relève ses fichiers (~15 s) :
                // le 25/09, un travail livré passait pour annulé. « Arrêter » et un accès retiré arrêtent toujours.
                || (MissionRunner::activeSeconds($mission) > MissionRunner::maxSeconds($mission, (int) $this->runtime->get('max_mission_seconds', 1)) && empty($mission['payload']['claude_ended_at']));
            // Arrêté par la durée maximale, il le dit : « a été arrêté » laissait croire à un clic de la personne,
            // et un montage coupé ne livrait rien (recette 26/09).
            if ($stop && empty($mission['payload']['cancel_requested']) && empty($mission['payload']['context_revoked'])
                && empty($mission['payload']['technical_restart_required']) && empty($mission['payload']['error']) && $this->runtime->enabled($mission['workspace_id'])) {
                $mission['payload']['error'] = 'mission_time_limit'; $mission = $this->store->save($mission);
            }
            [$workspace] = $this->access->identities($mission, false);
            if (isset($mission['payload']['configuration']['dream'])) {
                $this->billing->maintain($workspace, $mission);
                if (!$this->dreams) { throw new MissionException('dream_service_unavailable'); }
                if (!$this->store->sessionSlot($mission, ...$this->runtime->slots())) { return false; }
                $result = $this->dreams->tick($mission, $stop);
                if ($result === null) { return $this->waiting($mission, $run, 'running'); }
                $mission = $this->store->get($mission['id']); $mission['payload']['current_provider_credits'] = $result['cost'];
                $total = $this->total($mission, $result['cost']);
                if ($total === null) { throw new MissionException('usage_pending'); }
                return $this->finish($mission, $run, $result['status'], $total);
            }
            $commands = array_reverse(iterator_to_array($this->store->all('command', $mission['workspace_id'], $mission['id']), false));
            if (empty($mission['payload']['session_id'])) {
                if ($stop) { $total = $this->total($mission, 0.0); if ($total === null) { throw new MissionException('usage_pending'); } return $this->finish($mission, $run, 'cancelled', $total); }
                $this->runtime->admit($mission['workspace_id']);
                if (!$this->store->sessionSlot($mission, ...$this->runtime->slots())) { return false; }
                $this->billing->maintain($workspace, $mission);
                if (!empty($mission['payload']['session_creation_started'])) {
                    $matches = [];
                    foreach ($this->client->pages('/sessions') as $candidate) {
                        if (($candidate['metadata']['avatawork_mission'] ?? '') === $mission['id'] && ($candidate['metadata']['avatawork_attempt'] ?? '') === $mission['payload']['attempt_id']) { $matches[] = $candidate; }
                    }
                    if (count($matches) !== 1) { throw new MissionException('session_creation_requires_reconciliation'); }
                    $session = $matches[0];
                } else {
                    $prompt = $mission['payload']['prompt'];
                    foreach ($commands as $command) {
                        if ($command['status'] === 'pending' && ($command['payload']['type'] ?? '') === 'message') {
                            $prompt = $command['payload']['text']; $mission['payload']['initial_command_id'] = $command['id']; break;
                        }
                    }
                    // Moins d'un centime de plafond : la session ne peut pas s'ouvrir. Le travail attend un budget, comme
                    // à son plafond, au lieu de repasser sans fin par « en vérification » (recette t07, 30/09).
                    try { Profile::budget($mission); }
                    catch (MissionException $e) { if ($e->reason !== 'insufficient_credits') { throw $e; } return $this->waiting($mission, $run, 'waiting_budget'); }
                    $body = $this->configuration->build($mission, $prompt);
                    $mission['payload']['session_creation_started'] = true; $mission['payload']['attempt_started_at'] = time(); $mission = $this->store->save($mission);
                    try { $session = $this->client->request('POST', '/sessions', $body); }
                    catch (\Throwable $e) {
                        if (ManagedAgentsClient::rejected($e)) { $mission['payload']['session_creation_started'] = false; $this->store->save($mission); }
                        // An empty Claude account stops the work at once and says so, instead of 30 min
                        // « en vérification » (28/09). The admins were told by the client.
                        if ($e instanceof MissionException && $e->reason === 'usage_limit_exceeded') {
                            $mission['payload']['context_revoked'] = true; $mission['payload']['error'] = 'usage_limit_exceeded';
                            $this->store->save($mission);
                            return false;
                        }
                        throw $e;
                    }
                }
                $mission['payload']['session_id'] = ManagedAgentsClient::id($session['id']);
                $mission['status'] = 'running'; $mission = $this->store->save($mission, 'mission.session_created');
            }
            // Reprise dans la même session (t25) : elle reprend une place comme une session neuve.
            if (!$stop && $mission['status'] === 'queued' && !$this->store->sessionSlot($mission, ...$this->runtime->slots())) { return false; }
            $sid = $mission['payload']['session_id'];
            $this->store->create('provider_session', 'provider', $mission['owner_id'], Provider::resourceKey(Provider::ANTHROPIC, $sid),
                ['provider' => Provider::ANTHROPIC, 'session_id' => $sid], $mission['id'], 'active');
            if (isset($mission['payload']['initial_command_id'])) {
                $initial = $this->store->get($mission['payload']['initial_command_id']);
                if ($initial['status'] !== 'done') { $initial['status'] = 'done'; $this->store->save($initial); }
            }
            $session = $this->provider->session($sid);
            $history = new EventHistory($this->store, $this->client);
            $events = $history->read($mission);
            $session = $this->provider->session($sid);
            $session['stop_reason'] = EventHistory::stopReason($events);
            if (isset($mission['payload']['repeated_error'])) {
                $mission = $this->store->save(MissionErrorLimit::clear($mission));
            }
            $indexed = [];
            foreach ($events as $event) { $indexed[$event['id']] = $event; $this->capture($mission, $event); }
            if (($team = $mission['payload']['configuration']['profile']['anthropic']['agents'] ?? []) !== []) {
                // Specialists are created as `avatawork-<id>`: shown under the collaborator's name.
                $labels = [];
                foreach ($this->store->list('provider_resource', $mission['workspace_id'], $mission['id'], 500) as $resource) {
                    if (preg_match('/^specialist-(\d+)$/D', (string) ($resource['payload']['key'] ?? ''), $m) && isset($resource['payload']['remote']['name'])) {
                        $labels[$resource['payload']['remote']['name']] = $team[(int) $m[1]]['name'] ?? null;
                    }
                }
                foreach ($this->client->pages('/sessions/' . $sid . '/threads') as $thread) {
                    // The primary thread is the Agent itself, not a member of its team.
                    if (empty($thread['parent_thread_id'])) { continue; }
                    $row = $this->store->create('subagent', $mission['workspace_id'], $mission['owner_id'], $sid . ':' . $thread['id'], [], $mission['id']);
                    $row['payload'] = ['id' => $thread['id'], 'name' => $labels[$thread['agent']['name'] ?? ''] ?? $thread['agent']['name'] ?? (($thread['agent']['type'] ?? '') === 'advisor' ? 'Conseiller Claude' : 'Agent Claude'), 'parent_thread_id' => $thread['parent_thread_id'] ?? null, 'status' => $thread['status'] ?? 'unknown', 'result_available' => ($thread['status'] ?? '') === 'idle', 'model' => $thread['agent']['model']['id'] ?? $thread['agent']['model'] ?? null];
                    $this->store->save($row);
                    foreach ($history->read($mission, $thread['id']) as $event) {
                        $event['session_thread_id'] = $thread['id']; $indexed[$event['id']] = $event; $this->capture($mission, $event);
                    }
                }
            }
            $usage = $session['usage'] ?? null;
            $current = !empty($mission['payload']['configuration']['profile']['anthropic']['agents']) && !isset($usage['list_cost'])
                ? null : Usage::quote($usage, $mission['payload']['configuration']['profile']['credits']);
            $mission = $this->store->get($mission['id']);
            $current = ProviderCostReconciliation::quote($mission, $current);
            $mission['payload']['current_provider_credits'] = $current;
            $mission['payload']['provider_execution_status'] = $session['status'] ?? 'unknown';
            $mission['payload']['provider_usage'] = $usage;
            $mission['payload']['outcome_evaluations'] = $session['outcome_evaluations'] ?? [];
            $mission['payload']['provider_stop_reason'] = $session['stop_reason'];
            // Its turn over, the Agent waits for its takes or its render: that time is not work (t15).
            $refused = !$stop && ($session['status'] ?? '') === 'idle'
                && ($session['stop_reason']['type'] ?? '') === 'refusal';
            $ended = $refused || (!$stop && ($session['status'] ?? '') === 'idle'
                && ($session['stop_reason']['type'] ?? '') === 'end_turn');
            $mission['payload'] = MissionRunner::generationWait(
                $mission['payload'],
                $ended && (bool) $this->media?->waiting($mission),
            );
            $mission = $this->store->save($mission);
            if ($stop) {
                $this->provider->interrupt($sid, $mission['id'] . ':stop');
                if (!in_array($session['status'] ?? '', ['idle', 'terminated'], true)) { return $this->schedule($run); }
                foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $op) {
                    if (in_array($op['status'], ['pending', 'waiting_approval', 'approved', 'waiting_answer'], true)) { $op['status'] = 'rejected'; $this->store->save($op); }
                }
            } else {
                $this->billing->maintain($workspace, $mission);
                $blocked = false; $sent = false;
                foreach ($session['stop_reason']['event_ids'] ?? [] as $id) {
                    $event = $indexed[$id] ?? null;
                    if (!$event) { throw new MissionException('provider_action_event_missing'); }
                    if (($event['type'] ?? '') === 'agent.custom_tool_use') {
                        $result = $this->operations->call($this->store->get($mission['id']), $event['name'], $event['input'], 'claude:' . $sid . ':' . $id);
                        if (!in_array($result['status'], ['done', 'failed', 'rejected'], true)) { $blocked = true; continue; }
                        if (!$this->slot($mission)) {
                            return $this->schedule($run);
                        }
                        $this->outbox->send($mission, ['type' => 'user.custom_tool_result', 'custom_tool_use_id' => $id,
                            'content' => [['type' => 'text', 'text' => MissionStore::json($result)]]], 'result:' . $id); $sent = true;
                    } elseif (in_array($event['type'] ?? '', ['agent.tool_use', 'agent.mcp_tool_use'], true) && ($event['evaluated_permission'] ?? '') === 'ask') {
                        $op = $this->store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'native:' . $sid . ':' . $id,
                            ['name' => $event['name'] ?? $this->text('Claude tool'), 'arguments' => $event['input'] ?? [], 'fingerprint' => MissionStore::fingerprint($event),
                                'label' => ($event['type'] ?? '') === 'agent.mcp_tool_use' ? self::serverLabel($mission, (string) ($event['mcp_server_name'] ?? '')) . ' · ' . ($event['name'] ?? '') : null,
                                'native_provider' => Provider::ANTHROPIC, 'event_id' => $id, 'attempt_id' => $mission['payload']['attempt_id'], 'result' => null], $mission['id'], 'waiting_approval');
                        if (!in_array($op['status'], ['approved', 'rejected', 'done'], true)) { $blocked = true; continue; }
                        if ($op['status'] !== 'done') {
                            if (!$this->slot($mission)) {
                                return $this->schedule($run);
                            }
                            $this->outbox->send($mission, ['type' => 'user.tool_confirmation', 'tool_use_id' => $id,
                                'result' => $op['status'] === 'approved' ? 'allow' : 'deny'] + ($op['status'] === 'rejected' && !empty($op['payload']['refusal_reason']) ? ['deny_message' => $op['payload']['refusal_reason']] : []), 'confirmation:' . $id); $sent = true;
                            $op['status'] = 'done'; $op['payload']['result'] = ['credits' => 0, 'confirmation_sent' => true]; $this->store->save($op);
                        }
                    }
                }
                foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $op) {
                    if (!empty($op['payload']['native_provider'])) { continue; }
                    if ($op['status'] === 'approved') { $this->operations->call($this->store->get($mission['id']), $op['payload']['name'], $op['payload']['arguments'], $op['payload']['key']); }
                    $op = $this->store->get($op['id']);
                    if (str_starts_with($op['payload']['key'] ?? '', 'mcp:') && isset($op['payload']['approved_at']) && in_array($op['status'], ['done', 'failed', 'rejected'], true)) {
                        $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'operation-result:' . $op['id'],
                            ['type' => 'message', 'text' => 'Résultat confirmé Avatawork : ' . MissionStore::json($op['payload']['result'] ?? ['status' => $op['status']])], $mission['id']);
                    }
                }
                // Les prises revenues de fal deviennent un message pour l'Agent, envoyé dès qu'il peut le lire.
                // Relevées avant les sorties anticipées : une musique autorisée restait « en cours » tant que
                // d'autres actions attendaient un accord (recette 27/09).
                $this->media?->watch($mission);
                $fresh = $this->store->get($mission['id']); $fresh['payload']['budget_prior_provider_credits'] = $prior;
                $this->narrowBudget($fresh, $session, $sid);
                if ($sent && !$blocked) { return $this->waiting($mission, $run, 'running'); }
                // A question waits for the person's answer, not for an approval (recette 26/09:
                // ask_user showed as "needs your approval" under a questions card).
                if ($blocked) {
                    $asking = array_filter(iterator_to_array($this->store->all('operation', $mission['workspace_id'], $mission['id']), false), fn ($op) => $op['status'] === 'waiting_answer');
                    return $this->waiting($mission, $run, $asking !== [] ? 'waiting_user' : 'waiting_approval');
                }
                if (($session['stop_reason']['type'] ?? '') === 'budget_reached') {
                    // A routine nobody watches writes up what it found instead of stopping empty (t07, 06/10: the Veille
                    // spent its 300 credits on 9 searches in one turn and delivered nothing, four days out of four). One
                    // last turn, asked to answer without searching; the person still pays at most the signed cap.
                    // ponytail: fixed 20 ¢ allowance, the turn reads the whole context; size it from the context if it falls short.
                    $consumed = $usage['list_cost']['amount'] ?? null;
                    if (empty($mission['payload']['final_turn']) && empty($mission['payload']['auto_budget']) && $consumed !== null
                        && !in_array($mission['payload']['created_by_trigger'] ?? 'manual', ['manual', 'chat'], true)) {
                        $mission = $this->store->get($mission['id']); $mission['payload']['final_turn'] = true; $mission = $this->store->save($mission);
                        $this->client->request('POST', '/sessions/' . $sid, ['budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => (string) ((int) $consumed + 20), 'currency' => 'USD']]]);
                        $this->outbox->send($mission, ['type' => 'user.message', 'content' => [['type' => 'text', 'text' => 'Le budget de cette exécution est atteint. '
                            . 'Rédige maintenant ta réponse finale avec ce que tu as déjà trouvé, sans nouvelle recherche ni autre outil, et dis en une ligne ce qui reste à vérifier.']]], 'final-turn:' . $mission['id']);
                        return $this->waiting($mission, $run, 'running');
                    }
                    if (!empty($mission['payload']['auto_budget'])) {
                        // Une rafale de générations engage plusieurs tranches d'un coup : une seule ne rattrapait pas, et le travail
                        // s'arrêtait « budget atteint » avec un solde qui couvrait (30/09, 16 plans lancés ensemble).
                        $p = $mission['payload']; $rate = (float) ($p['configuration']['profile']['credits']['credits_per_usd'] ?? 0);
                        $needed = (float) ($usage['list_cost']['amount'] ?? 0) * $rate / 100 / 0.75 + (float) ($p['budget_prior_provider_credits'] ?? $p['charged_base'] ?? 0)
                            + (float) ($p['review_credits'] ?? 0) + (float) ($p['tool_committed_credits'] ?? 0);
                        $mission = $this->extendBudget($workspace, $mission, (string) ($session['budget']['max_list_cost']['amount'] ?? 'initial'), $needed - (float) $p['credit_cap']);
                    }
                    $budget = Profile::budget($mission);
                    $limit = (int) $budget['max_list_cost']['amount'];
                    $consumed = $usage['list_cost']['amount'] ?? null;
                    if ($consumed !== null && $limit > (int) $consumed && $limit > (int) ($session['budget']['max_list_cost']['amount'] ?? PHP_INT_MAX)) {
                        // Setting an absolute budget is reconciled against GET before retrying a lost response.
                        if (!$this->slot($mission)) {
                            return $this->schedule($run);
                        }
                        $this->client->request('POST', '/sessions/' . $sid, ['budget' => $budget]);
                        return $this->waiting($mission, $run, 'running');
                    }
                    // Un film écrit juste avant le plafond se livre sans attendre « Arrêter » (23/09).
                    // À chaque passage : la sortie apparaît chez Anthropic quelques secondes après l'arrêt.
                    foreach ($this->provider->files($sid) as $file) { $this->artifacts->capture($mission, $file); }
                    return $this->waiting($mission, $run, 'waiting_budget');
                }
                $commands =array_reverse(iterator_to_array($this->store->all('command', $mission['workspace_id'], $mission['id']), false));
                foreach ($commands as $command) {
                    if ($command['status'] !== 'pending' || ($command['payload']['type'] ?? '') !== 'message' || $command['id'] === ($mission['payload']['initial_command_id'] ?? null)) { continue; }
                    if ($command['owner_id'] !== $mission['owner_id'] && !in_array($command['owner_id'], $mission['payload']['collaborators'] ?? [], true)) { $command['status'] = 'rejected'; $this->store->save($command); continue; }
                    // Contact sheets of the takes that just came back (t14) ride along as images.
                    $images = array_map(fn ($image) => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image['media_type'], 'data' => $image['data']]],
                        array_values(array_filter((array) ($command['payload']['images'] ?? []), fn ($image) => is_array($image) && isset($image['media_type'], $image['data']))));
                    if (!$this->slot($mission)) {
                        return $this->schedule($run);
                    }
                    $this->outbox->send($mission, ['type' => 'user.message', 'content' => [['type' => 'text', 'text' => $command['payload']['text']], ...$images]], $command['id']);
                    $command['status'] = 'done'; $this->store->save($command);
                    return $this->waiting($mission, $run, 'running');
                }
            }
            $terminal = $stop || $ended || ($session['status'] ?? '') === 'terminated';
            if (!$terminal) { return $this->waiting($mission, $run, 'running'); }
            if (!$stop && !$refused && ($session['status'] ?? '') !== 'terminated') {
                foreach ($session['outcome_evaluations'] ?? [] as $evaluation) {
                    if (!in_array($evaluation['result'] ?? '', ['satisfied', 'max_iterations_reached', 'failed', 'interrupted'], true)) { return $this->waiting($mission, $run, 'running'); }
                }
            }
            // Un tour fini en attendant ses prises n'est pas un travail fini.
            if (!$stop && $this->media?->waiting($mission)) { return $this->waiting($mission, $run, 'running'); }
            $pending = [];
            foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $op) {
                if (!in_array($op['status'], ['done', 'failed', 'rejected'], true)) { $pending[] = $op; }
            }
            if ($pending !== []) { return $this->waiting($mission, $run, in_array('waiting_answer', array_column($pending, 'status'), true) ? 'waiting_user' : 'waiting_approval'); }
            if (($mission['payload']['configuration']['profile']['environment']['type'] ?? '') === 'anthropic_self_hosted' && empty($mission['payload']['worker_outputs_complete'])) { return $this->waiting($mission, $run, 'reconciliation'); }
            foreach ($this->provider->files($sid) as $file) { $this->artifacts->capture($mission, $file); }
            // Provider output uploads may lag the end_turn event. Keep the run alive for a second collection pass.
            if (!isset($mission['payload']['claude_outputs_after'])) {
                $mission['payload']['claude_outputs_after'] = time() + 15;
                if ($ended) {
                    $mission['payload']['claude_ended_at'] = time();
                }
                $this->store->save($mission); return $this->schedule($run);
            }
            if (time() < $mission['payload']['claude_outputs_after']) { return $this->schedule($run); }
            if (!$stop && ($session['stop_reason']['type'] ?? '') === 'end_turn') {
                foreach (array_reverse($events) as $event) {
                    if (($event['type'] ?? '') !== 'agent.message') { continue; }
                    $text = implode("\n", array_column(array_filter($event['content'] ?? [], fn ($c) => ($c['type'] ?? '') === 'text'), 'text'));
                    if ($text !== '') { $event['avatawork_final'] = true; $this->capture($mission, $event); $this->artifacts->text($mission, 'claude:' . $sid . ':' . $event['id'], $text); }
                    break;
                }
            }
            $reported = !$stop ? MissionTools::reportedFailure($this->store->all('operation', $mission['workspace_id'], $mission['id']), $mission['payload']['attempt_id'] ?? null) : null;
            if ($reported !== null) {
                $mission = $this->store->get($mission['id']);
                $mission['payload']['error'] = $reported['status'] === 'blocked' ? 'agent_blocked' : 'agent_failed';
                $mission['payload']['failure_reason'] = $reported['reason'];
                $mission['payload']['reported_status'] = $reported['status'];
                $mission = $this->store->save($mission);
            }
            if ($refused && $reported === null) {
                $mission = $this->store->get($mission['id']);
                $mission['payload']['error'] = 'model_refused';
                $mission['payload']['failure_reason'] = $this->text(self::REFUSED, $this->reader($mission));
                $mission = $this->store->save($mission);
            }
            // Des plans produits et aucun film remis : ce n'est pas « C'est fait » (t25, 30/09 : 22 plans payés, la main
            // rendue sans montage). Un rappel dans la même session, une fois ; s'il rend encore la main sans film, le
            // travail est interrompu et se reprend d'un clic.
            $undelivered = !$stop && $reported === null && ($session['stop_reason']['type'] ?? '') === 'end_turn' && MissionMedia::undelivered($this->store, $mission);
            if ($undelivered) {
                $mission = $this->store->get($mission['id']);
                if (empty($mission['payload']['delivery_reminded'])) {
                    $mission['payload']['delivery_reminded'] = true;
                    unset($mission['payload']['claude_outputs_after'], $mission['payload']['claude_ended_at']);
                    $mission = $this->store->save($mission);
                    $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':deliver:' . $mission['payload']['attempt_id'],
                        ['type' => 'message', 'text' => self::DELIVER], $mission['id']);
                    return $this->waiting($mission, $run, 'running');
                }
                $mission['payload']['error'] = 'no_deliverable'; $mission = $this->store->save($mission);
            }
            // t14 : un film ne part pas sans avoir été vu. Remis sans visionnage, ou vu avec des défauts et pas revu, il
            // revient à l'Agent une fois, dans la même session ; les deux visionnages du travail bornent la boucle.
            $unseen = !$stop && $reported === null && !$undelivered && ($session['stop_reason']['type'] ?? '') === 'end_turn' && $this->media?->canReview()
                ? MissionMedia::unreviewed($this->store, $mission) : [];
            if ($unseen !== []) {
                $mission = $this->store->get($mission['id']);
                if (empty($mission['payload']['review_reminded'])) {
                    $mission['payload']['review_reminded'] = true;
                    unset($mission['payload']['claude_outputs_after'], $mission['payload']['claude_ended_at']);
                    $mission = $this->store->save($mission);
                    $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':review:' . $mission['payload']['attempt_id'],
                        ['type' => 'message', 'text' => sprintf(self::REVIEW, implode(', ', $unseen))], $mission['id']);
                    return $this->waiting($mission, $run, 'running');
                }
                // Rappelé et toujours pas revu : le film reste livré, et cela se lit dans le travail.
                $mission['payload']['unreviewed_films'] = $unseen; $mission = $this->store->save($mission, 'mission.film_unreviewed', ['films' => $unseen]);
            }
            $cost = $this->total($mission, $current);
            if ($cost === null) { throw new MissionException('usage_pending'); }
            $failed = ($session['status'] ?? '') === 'terminated' || $refused || $undelivered || $reported !== null;
            return $this->finish($mission, $run, $stop ? 'cancelled' : ($failed ? 'failed' : 'succeeded'), $cost);
        } catch (\Throwable $error) {
            if ($error instanceof MissionException && $error->reason === 'mission_lease_lost') { return false; }
            // A send not yet seen in the session's history: the next pass looks again, then resends (Outbox, t19).
            if ($error instanceof MissionException && $error->reason === 'provider_command_unconfirmed') { if (isset($run)) { $this->schedule($run); } return false; }
            if (isset($mission)) {
                $mission = $this->store->get($mission['id']);
                $reason = $error instanceof MissionException ? $error->reason : 'provider_or_worker_unavailable';
                $owner = $this->reader($mission);
                $max = (int) $this->runtime->get('max_repeated_errors', MissionErrorLimit::DEFAULT_MAX_ATTEMPTS);
                $tracked = MissionErrorLimit::track($mission, $reason, $max, fn (string $tpl, array $params): string => $this->text($tpl, $owner, $params));
                $mission = $tracked['mission'];
                $mission['payload']['error'] = $reason;
                if ($tracked['stopped'] && isset($run)) {
                    $this->store->save($mission, 'mission.provider_error', ['provider' => Provider::ANTHROPIC, 'reason' => $reason,
                        'count' => $tracked['count'], 'stopped' => true, 'detail' => mb_substr(get_class($error) . ': ' . $error->getMessage(), 0, 300)]);
                    return $this->stopOnRepeatedError($this->store->get($mission['id']), $run);
                }
                $mission['status'] = 'reconciliation';
                if (($mission['payload']['error'] ?? '') === 'usage_pending') { $mission['payload']['financial_status'] = 'reconciliation'; }
                // La cause reste lisible : sans elle, un premier échec masqué par une réconciliation ne se diagnostique pas.
                $this->store->save($mission, 'mission.provider_error', ['provider' => Provider::ANTHROPIC, 'reason' => $mission['payload']['error'],
                    'detail' => mb_substr(get_class($error) . ': ' . $error->getMessage(), 0, 300)]);
            }
            if (isset($run)) { $this->schedule($run); }
            return false;
        } finally { $this->client->guard(null); $this->store->release($runId, $lease); }
    }

    /** Terminates the mission and its worker run when the same error repeats past the limit. */
    private function stopOnRepeatedError(array $mission, array $run): bool
    {
        $cost = empty($mission['payload']['session_id'])
            ? ((new MissionAttempts($this->store))->previousCost($mission) ?? 0.0)
            : (isset($mission['payload']['current_provider_credits']) ? $this->total($mission, (float) $mission['payload']['current_provider_credits']) : null);
        if ($cost !== null) {
            return $this->finish($mission, $run, 'failed', $cost);
        }
        $mission['status'] = 'failed';
        $mission['payload']['execution_status'] = 'failed';
        $mission['payload']['financial_status'] = 'reconciliation';
        $mission['payload']['finished_at'] = time();
        $mission = $this->store->save($mission, 'mission.finished', ['status' => 'failed']);
        (new MissionAttempts($this->store))->snapshot($mission);
        foreach ($this->store->all('provider_session', 'provider', $mission['id']) as $mapping) { $mapping['status'] = 'idle'; $this->store->save($mapping); }
        $this->store->releaseSessionSlot($mission);
        MissionRetention::schedule($this->store, $mission);
        foreach ($this->store->all('command', $mission['workspace_id'], $mission['id']) as $command) {
            if ($command['status'] === 'pending') { $command['status'] = 'rejected'; $this->store->save($command); }
        }
        $this->store->create('trigger_event', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':finished',
            ['type' => 'mission.failed', 'triggered' => ($mission['payload']['created_by_trigger'] ?? 'manual') !== 'manual'], $mission['id']);
        $run['status'] = 'done';
        $this->store->save($run);

        return true;
    }
    /**
     * Le budget de la session Claude ne connaît que sa réflexion : fixé à l'ouverture,
     * il ignorait les générations lancées ensuite (23/09 : 341 de réflexion + 35,75 de
     * générations pour un plafond de 300). On le ramène à ce qui reste vraiment.
     */
    private function narrowBudget(array $mission, array $session, string $sid): void
    {
        $remote = $session['budget']['max_list_cost']['amount'] ?? null;
        // The final turn's allowance stays until it ends (t07).
        if ($remote === null || !empty($mission['payload']['final_turn'])) { return; }
        try { $budget = Profile::budget($mission); }
        catch (MissionException $e) { if ($e->reason !== 'insufficient_credits') { throw $e; } $budget = ['type' => 'limit', 'max_list_cost' => ['amount' => '1', 'currency' => 'USD']]; }
        if ((int) $budget['max_list_cost']['amount'] >= (int) $remote) { return; }
        // Un refus (session occupée) se rejoue au passage suivant ; le plafond Avatawork reste la limite facturée.
        try { $this->client->request('POST', '/sessions/' . $sid, ['budget' => $budget]); } catch (MissionException) {}
    }
    private function extendBudget(\Workspace\Domain\Entities\WorkspaceEntity $workspace, array $mission, string $remoteLimit, float $shortfall = 0): array
    {
        $key = $mission['payload']['attempt_id'] . ':claude-budget:' . $remoteLimit;
        $row = $this->store->byKey('budget_extension', $mission['workspace_id'], $key);
        if (!$row) {
            $slice = (float) ($mission['payload']['budget_slice'] ?? 1);
            $amount = min($slice * max(1, (int) ceil($shortfall / max($slice, 1))), MissionBilling::available($workspace) ?? PHP_FLOAT_MAX);
            if ($amount <= 0) { return $mission; }
            $row = $this->store->create('budget_extension', $mission['workspace_id'], $mission['owner_id'], $key, ['amount' => $amount], $mission['id']);
        }
        if (empty($row['payload']['reservation_id'])) {
            try { $row['payload']['reservation_id'] = $this->billing->reserve($workspace, $mission, $key, (float) $row['payload']['amount']); }
            catch (\Ai\Domain\Exceptions\InsufficientCreditsException) { return $mission; }
            $row = $this->store->save($row);
        }
        return $this->store->save(MissionBilling::grow($this->store->get($mission['id']), $row['payload']['reservation_id'], (float) $row['payload']['amount']));
    }
    private function total(array $mission, ?float $current): ?float
    {
        $previous = (new MissionAttempts($this->store))->previousCost($mission);
        if ($current === null || $previous === null) { return null; }
        $total = $current + $previous + (float) ($mission['payload']['review_credits'] ?? 0);
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $op) {
            if ($op['status'] === 'rejected' || ($op['status'] === 'failed' && ($op['payload']['result'] ?? null) === null)) { continue; }
            $cost = $op['payload']['result']['credits'] ?? null;
            if (!is_numeric($cost) || !is_finite((float) $cost) || $cost < 0) { return null; }
            $total += $cost;
        }
        return $total;
    }
    private function capture(array $mission, array $event): void
    {
        $type = $event['type'] ?? '';
        $item = ['id' => $event['id'], 'status' => 'completed', 'subagent_id' => $event['session_thread_id'] ?? null];
        if ($type === 'agent.message') {
            $item += ['type' => 'message', 'role' => 'assistant', 'phase' => !empty($event['avatawork_final']) ? 'final_answer' : 'commentary', 'content' => array_map(fn ($c) => ($c['type'] ?? '') === 'text' ? ['type' => 'output_text', 'text' => $c['text']] : ['type' => 'redacted'], $event['content'] ?? [])];
        } elseif ($type === 'agent.mcp_tool_result') {
            // The result lands on the call it answers, cut before it is stored.
            $use = $this->store->byKey('item', $mission['workspace_id'], Provider::ANTHROPIC . ':' . $mission['payload']['attempt_id'] . ':' . ($event['mcp_tool_use_id'] ?? $event['tool_use_id'] ?? ''));
            if (!$use) { return; }
            $text = '';
            foreach (is_array($event['content'] ?? null) ? $event['content'] : [] as $part) { $text .= is_string($part['text'] ?? null) ? $part['text'] . "\n" : ''; }
            $use['payload']['item']['output'] = mb_substr(trim($text), 0, 8000);
            $use['payload']['item']['output_length'] = mb_strlen(trim($text));
            if (($event['is_error'] ?? false) === true) { $use['payload']['item']['status'] = 'failed'; }
            $this->store->save($use);
            return;
        } elseif (in_array($type, ['agent.tool_use', 'agent.mcp_tool_use', 'agent.custom_tool_use'], true)) {
            $item += ['type' => 'mcp_call', 'name' => $event['name'] ?? '', 'server_label' => self::serverLabel($mission, (string) ($event['mcp_server_name'] ?? '')), 'output' => '',
                    'label' => $type === 'agent.custom_tool_use' ? self::toolLabel($mission, (string) ($event['name'] ?? ''), is_array($event['input'] ?? null) ? $event['input'] : []) : null]
                + ($type === 'agent.mcp_tool_use' ? ['arguments' => $event['input'] ?? []] : [])
                // Un outil natif (bash, write, web_fetch…) : ce qui le dit en une phrase, pas le contenu d'un fichier écrit (25/09).
                + ($type === 'agent.tool_use' ? ['native' => true, 'arguments' => array_map(fn ($v) => mb_substr((string) $v, 0, 2000),
                    array_filter(array_intersect_key(is_array($event['input'] ?? null) ? $event['input'] : [], array_flip(['command', 'file_path', 'path', 'url', 'query', 'pattern'])), 'is_scalar'))] : []);
        } elseif (str_starts_with($type, 'span.outcome_evaluation_')) {
            $item += ['type' => 'message', 'phase' => 'commentary', 'content' => [['type' => 'output_text', 'text' => $this->text('Evaluation: :result', null, [':result' => is_string($event['result'] ?? null) ? $event['result'] : $type])]]];
        } else { return; }
        $row = $this->store->create('item', $mission['workspace_id'], $mission['owner_id'], Provider::ANTHROPIC . ':' . $mission['payload']['attempt_id'] . ':' . $event['id'], ['item' => $item], $mission['id']);
        if ($row['payload']['item'] !== $item) { $row['payload']['item'] = $item; $this->store->save($row); }
    }
    /** An Avatawork action reads by its label (« Voir les modèles d'image et de vidéo »), not « Claude · list_media_models » (recette 26/09). */
    public static function toolLabel(array $mission, string $name, array $arguments = []): ?string
    {
        // La liste des modèles sert aussi aux voix, musiques, styles… : elle dit ce qu'elle parcourt.
        if ($name === 'list_media_models') {
            $kind = match ($arguments['kind'] ?? '') { 'image' => 'image', 'video' => 'video', 'music' => 'music', 'voice' => 'voice', 'style' => 'style', 'cinema' => 'cinema', 'preset' => 'preset', default => null };
            if ($kind !== null) {
                return ['image' => 'Choisir un modèle d’image', 'video' => 'Choisir un modèle vidéo', 'music' => 'Choisir un modèle de musique',
                    'voice' => 'Choisir une voix', 'style' => 'Parcourir les styles', 'cinema' => 'Parcourir les choix de mise en scène', 'preset' => 'Parcourir les préréglages'][$kind];
            }
        }
        // « Garder un fichier du montage » sous le film final ne disait pas ce qu'il range (recette 27/09).
        if ($name === 'keep_output' && ($file = basename((string) ($arguments['path'] ?? ''))) !== '') {
            return 'Ranger « ' . mb_substr($file, 0, 80) . ' » dans la Bibliothèque';
        }
        // The page tools are not in the profile: a work gets them from its page (e18, e24).
        if (isset(MissionTools::PAGE_LABELS[$name])) { return MissionTools::PAGE_LABELS[$name]; }
        if ($name === MissionTools::TRACKING) {
            return MissionTools::TRACKING_LABEL;
        }
        if ($name === MissionTools::FOLDER_DOCUMENTS) {
            return MissionTools::FOLDER_DOCUMENTS_LABEL;
        }
        if ($name === MissionTools::REPORT_FAILURE) {
            return MissionTools::REPORT_FAILURE_LABEL;
        }
        if (isset(MissionTools::DOOR_LABELS[$name])) { return MissionTools::DOOR_LABELS[$name]; }
        if (isset(MissionGestures::LABELS[$name])) { return MissionGestures::LABELS[$name]; }
        $label = $mission['payload']['configuration']['profile']['tools'][$name]['label'] ?? null;
        return is_string($label) && $label !== '' ? $label : null;
    }
    /** A workspace connection reads by its own name (« L'Agence X · lire »), not « Claude ». */
    public static function serverLabel(array $mission, string $server, string $otherwise = 'Claude'): string
    {
        if (preg_match('/^mcp_(\d+)$/D', $server, $m)) {
            return (string) ($mission['payload']['configuration']['mcp_connections'][(int) $m[1]]['name'] ?? $otherwise);
        }
        return $otherwise;
    }
    /** Une place parmi les sessions simultanées, prise avant d'ouvrir ou de relancer la session. */
    private function slot(array $mission): bool
    {
        return $this->store->sessionSlot($mission, ...$this->runtime->slots());
    }
    private function schedule(array $run): bool
    {
        $run['next_at'] = time() + (int) $this->runtime->get('poll_seconds', 5); $this->store->save($run); return false;
    }
    private function waiting(array $mission, array $run, string $state): bool
    {
        $mission = $this->store->get($mission['id']); $mission['status'] = $state; $mission['payload']['execution_status'] = $state;
        // Une attente de quelqu'un rend la place : le 25/09, un travail « en attente de
        // budget » depuis 7 h bloquait tout autre travail. Elle se reprend avant la relance.
        if (in_array($state, ['waiting_approval', 'waiting_user', 'waiting_budget'], true)) { $mission['payload']['waiting_since'] ??= time(); }
        elseif (isset($mission['payload']['waiting_since'])) { $mission['payload']['waited_seconds'] = ($mission['payload']['waited_seconds'] ?? 0) + time() - $mission['payload']['waiting_since']; unset($mission['payload']['waiting_since']); }
        $this->store->save($mission, 'mission.updated');
        if (isset($mission['payload']['waiting_since'])) {
            $this->store->releaseSessionSlot($mission);
        }
        return $this->schedule($run);
    }
    private function finish(array $mission, array $run, string $status, float $cost): bool
    {
        [$workspace] = $this->access->identities($mission, false);
        $mission['status'] = $status;
        $mission['payload']['charged_credits'] = $this->billing->settle($workspace, $mission, $cost);
        $mission['payload']['observed_credits'] = $cost; $mission['payload']['execution_status'] = $status;
        $mission['payload']['financial_status'] = 'settled'; $mission['payload']['finished_at'] = time();
        $mission['payload']['absorbed_credits'] = max(0, $cost - $mission['payload']['charged_credits']);
        if (in_array($mission['payload']['error'] ?? '', ['usage_pending', 'provider_or_worker_unavailable'], true)) { unset($mission['payload']['error']); }
        $mission = $this->store->save($mission, 'mission.finished', ['status' => $status]);
        (new MissionAttempts($this->store))->snapshot($mission); (new MissionMandates($this->store))->settle($mission);
        foreach ($this->store->all('provider_session', 'provider', $mission['id']) as $mapping) { $mapping['status'] = 'idle'; $this->store->save($mapping); }
        $this->store->releaseSessionSlot($mission); MissionRetention::schedule($this->store, $mission);
        foreach ($this->store->all('command', $mission['workspace_id'], $mission['id']) as $command) {
            if ($command['status'] === 'pending') { $command['status'] = in_array($command['payload']['type'] ?? '', ['cancel', 'delete'], true) ? 'done' : 'rejected'; $this->store->save($command); }
        }
        $this->store->create('trigger_event', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':finished', ['type' => 'mission.' . $status, 'triggered' => ($mission['payload']['created_by_trigger'] ?? 'manual') !== 'manual'], $mission['id']);
        $run['status'] = 'done'; $this->store->save($run); return true;
    }
}
