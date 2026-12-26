<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\OpenAi\AgentsClient;
use AgentWork\Infrastructure\OpenAi\SessionConfiguration;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;

/** One bounded reconciliation pass. Durable state, not an HTTP connection, owns the mission. */
final class MissionRunner
{
    public function __construct(private MissionStore $store, private MissionAccess $access, private RuntimeProfile $profile,
        private AgentsClient $client, private SessionConfiguration $configuration, private OperationGateway $operations,
        private MissionArtifacts $artifacts, #[\Easy\Container\Attributes\Inject(MissionBilling::class)] private MissionBillingInterface $billing, private ?ClaudeMissionRunner $claude = null, private ?MissionMedia $media = null,
        private ?\AgentWork\Application\McpForAgents $mcp = null) {}

    public function tick(string $runId): bool
    {
        $dispatch = $this->store->get($runId);
        if ($dispatch['kind'] === 'run' && $dispatch['status'] !== 'done') {
            $target = $this->store->get($dispatch['parent_id']);
            if (\AgentWork\Domain\Provider::mission($target) === \AgentWork\Domain\Provider::ANTHROPIC) {
                if (!$this->claude) { throw new MissionException('provider_adapter_unavailable'); }
                return $this->claude->tick($runId);
            }
        }
        $token = $this->store->claim($runId, 300);
        if (!$token) { return false; }
        try {
            $run = $this->store->get($runId);
            if ($run['kind'] !== 'run' || $run['status'] === 'done') { return true; }
            $mission = $this->store->get($run['parent_id']);
            $mission = (new MissionAttempts($this->store))->ensure($mission);
            $this->currentProviderCredits = null;
            $this->providerToolFailures = []; $this->callNames = [];
            try {
                $this->access->audience($mission);
                // A workspace MCP connection withdrawn since the launch stops the work.
                if (!empty($mission['payload']['configuration']['mcp_connections'])) {
                    if (!$this->mcp) { throw new MissionException('connection_service_unavailable'); }
                    try { $this->mcp->forSession($mission); }
                    catch (\AgentWork\Domain\AgentMcpException $e) { throw new MissionException($e->reason . ':' . ($e->details['connection_id'] ?? ''), 403); }
                }
            } catch (MissionException $error) {
                $mission['payload']['context_revoked'] = true;
                $mission['payload']['error'] = $error->reason;
                $mission = $this->store->save($mission, 'mission.access_revoked');
            }
            $commands = array_reverse(iterator_to_array($this->store->all('command', $mission['workspace_id'], $mission['id']), false));
            // La limite de durée est à part : un tour dont le travail est fini
            // peut la dépasser le temps que le fournisseur le clôture.
            $timedOut = self::activeSeconds($mission) > self::maxSeconds($mission, (int) $this->profile->get('max_mission_seconds', 1));
            $stop = !$this->profile->enabled($mission['workspace_id']) || $mission['payload']['context_revoked']
                || !empty($mission['payload']['technical_restart_required'])
                || ($mission['payload']['cancel_requested'] ?? false);
            $delete = false;
            foreach ($commands as $command) {
                if ($command['status'] !== 'pending') { continue; }
                if (in_array($command['payload']['type'], ['cancel', 'delete'], true)) { $stop = true; $delete = $delete || $command['payload']['type'] === 'delete'; }
            }
            $requestedStop = $stop;
            $stop = $stop || $timedOut;
            // Arrêté par la durée maximale, il le dit (recette 26/09), comme ClaudeMissionRunner.
            if ($timedOut && !$requestedStop && empty($mission['payload']['error'])) { $mission['payload']['error'] = 'mission_time_limit'; $mission = $this->store->save($mission); }
            if (!$mission['payload']['session_id']) {
                if ($stop && empty($mission['payload']['session_creation_started'])) {
                    $mission['status'] = 'cancelled'; $this->finish($mission, $run, 0); return true;
                }
                $this->profile->admit($mission['workspace_id']);
                if (!$this->store->sessionSlot($mission, ...$this->profile->slots())) { return false; }
                if ($mission['payload']['session_creation_started']) {
                    // Creation has no documented exactly-once contract. Recover by metadata; never start another paid turn blindly.
                    $matches = [];
                    foreach ($this->client->pages('/agents/sessions') as $session) {
                        if (($session['metadata']['avatawork_mission'] ?? '') === $mission['id'] && (($session['metadata']['avatawork_attempt'] ?? null) === $mission['payload']['attempt_id'] || (($mission['payload']['attempt_number'] ?? 1) === 1 && !isset($session['metadata']['avatawork_attempt'])))) { $matches[] = $session; }
                    }
                    // A 429 explicitly refuses creation. A 5xx or a lost reply
                    // can hide a session that appears in the listing later:
                    // never pay for a second session based on an empty scan.
                    $failedAt = (int) ($mission['payload']['session_creation_failed_at'] ?? 0);
                    if ($matches === [] && !empty($mission['payload']['session_creation_refused'])
                        && $failedAt > 0 && time() - $failedAt >= 30) {
                        $mission['payload']['session_creation_started'] = false;
                        unset($mission['payload']['session_creation_failed_at'], $mission['payload']['session_creation_refused']);
                        $this->store->save($mission, 'mission.session_creation_retried');
                        return false;
                    }
                    if (count($matches) !== 1) { throw new MissionException('session_creation_requires_reconciliation'); }
                    $session = $matches[0];
                } else {
                    $configuration = $this->configuration->build($mission);
                    foreach ($commands as $initial) {
                        if ($initial['status'] !== 'pending' || ($initial['payload']['type'] ?? '') !== 'message') { continue; }
                        $configuration['input'] = $this->configuration->input($mission, $initial['payload']['text']);
                        $mission['payload']['initial_command_id'] = $initial['id']; break;
                    }
                    $mission['payload']['session_creation_started'] = true;
                    $mission['payload']['attempt_started_at'] = time();
                    $mission = $this->store->save($mission);
                    $configuration['metadata']['avatawork_attempt'] = $mission['payload']['attempt_id'];
                    try { $session = $this->client->createSession($configuration, $mission['id'], $mission['workspace_id']); }
                    catch (\Throwable $error) {
                        // A reset or 5xx is ambiguous even if the provider's
                        // first list page is empty. Only 429 may retry later.
                        if (!$error instanceof MissionException || preg_match('/^agents_http_(429|5\d\d)$/', $error->reason)) {
                            $failed = $this->store->get($mission['id']);
                            $failed['payload']['session_creation_failed_at'] = time();
                            $failed['payload']['session_creation_refused'] = $error instanceof MissionException
                                && $error->reason === 'agents_http_429';
                            $this->store->save($failed);
                        }
                        throw $error;
                    }
                }
                $mission['payload']['session_id'] = $this->client->id($session['id']);
                $mission['status'] = 'running';
                $mission = $this->store->save($mission, 'mission.session_created');
            }
            $sid = $this->client->id($mission['payload']['session_id']);
            if (!empty($mission['payload']['initial_command_id'])) {
                $initial = $this->store->get($mission['payload']['initial_command_id'], $mission['workspace_id']);
                if ($initial['status'] !== 'done') { $initial['status'] = 'done'; $this->store->save($initial); }
                $commands = array_values(array_filter($commands, fn ($c) => $c['id'] !== $initial['id']));
            }
            if ($delete) { $this->store->create('cleanup', $mission['workspace_id'], $mission['owner_id'], $mission['id'], [], $mission['id']); }
            $providerSession = $this->store->create('provider_session', 'provider', $mission['owner_id'], $sid, [], $mission['id'], 'active');
            if ($providerSession['status'] !== 'active') { $providerSession['status'] = 'active'; $this->store->save($providerSession); }
            $session = $this->client->session($sid);
            // Le bac à sable du fournisseur disparaît après une heure sans
            // activité, et ce délai n'est pas réglable. Une demande garée sur
            // une question plus longtemps que ça ne retrouvera ni ses fichiers
            // ni ses paquets : l'arrêter en le disant vaut mieux que de la
            // laisser croire qu'elle peut continuer.
            $idle = (int) $this->profile->get('environment_idle_seconds', 3300);
            $lastActive = (int) ($session['last_active_at'] ?? 0);
            if (!$stop && $idle > 0 && $lastActive > 0
                && ($mission['payload']['configuration']['profile']['environment']['type'] ?? 'none') === 'openai_hosted'
                && in_array($mission['status'], ['waiting_approval', 'waiting_user', 'waiting_budget'], true)
                && time() - $lastActive > $idle) {
                $stop = true;
                $mission['payload']['error'] = 'environment_expired';
                $mission = $this->store->save($mission, 'mission.environment_expired', ['idle_seconds' => time() - $lastActive]);
            }
            if ($mission['status'] === 'reconciliation') {
                $mission['status'] = 'running';
                // La panne du passage précédent (seul le catch pose error_detail) est
                // surmontée : elle ne reste pas affichée sur une demande qui repart.
                if (isset($mission['payload']['error_detail'])) {
                    unset($mission['payload']['error'], $mission['payload']['error_detail']);
                }
                $mission = $this->store->save($mission);
            }
            $turns = iterator_to_array($this->client->pages('/agents/sessions/' . $sid . '/turns', ['order' => 'asc']), false);
            $latest = $turns === [] ? null : $turns[array_key_last($turns)];
            if ($stop && $turns === [] && ($session['status'] ?? '') === 'idle') { $mission['status'] = 'cancelled'; $this->finish($mission, $run, 0); return true; }
            $known = 0.0;
            $observed = $this->usage($mission, $turns, $known);
            $mission['payload']['observed_credits'] = $observed;
            $mission['payload']['known_provider_credits'] = $known;
            if ($this->providerToolFailures !== []) { $mission['payload']['provider_tool_failures'] = count($this->providerToolFailures); }
            $mission['payload']['current_provider_credits'] = $this->currentProviderCredits;
            // Ce que le dernier tour a consommé de la fenêtre du modèle. Le
            // fournisseur ne donne pas la taille de la fenêtre : elle est
            // déclarée à la publication, et sans elle on n'affiche rien.
            $window = (int) ($mission['payload']['configuration']['profile']['context_window'] ?? 0);
            $used = (int) ($latest['usage']['total_tokens'] ?? 0);
            $mission['payload']['context_left'] = $window > 0 && $used > 0
                ? max(0, (int) round(100 - min(100, $used * 100 / $window)))
                : null;
            if ($this->nativeMeasure !== null) { $mission['payload']['native_measure'] = $this->nativeMeasure; }
            [$billingWorkspace] = $this->access->identities($mission);
            $engaged = $known + (float) ($mission['payload']['tool_committed_credits'] ?? 0);
            if (!empty($mission['payload']['auto_budget']) && MissionBilling::mustAsk($mission)) {
                $mission['payload']['auto_budget'] = false;
            }
            if (!$stop && !empty($mission['payload']['auto_budget']) && $engaged >= 0.8 * (float) $mission['payload']['credit_cap']) {
                // La tranche s'étend d'elle-même tant que le solde de l'espace couvre.
                $slice = (float) ($mission['payload']['budget_slice'] ?? $mission['payload']['credit_cap']);
                // Une rafale de générations engage plusieurs tranches d'un coup : une seule ne rattrapait pas, et le travail
                // s'arrêtait « budget atteint » avec un solde qui couvrait (30/09, 16 plans lancés ensemble).
                $slices = $slice > 0 ? max(1, (int) ceil(($engaged / 0.8 - (float) $mission['payload']['credit_cap']) / $slice)) : 1;
                $extension = $this->billing->extend(
                    $billingWorkspace,
                    $mission,
                    MissionBilling::growthKey($mission),
                    $slice * $slices,
                );
                if ($extension !== null) { $mission = MissionBilling::grow($mission, $extension['id'], $extension['amount']); }
            }
            $budgetStop = $engaged >= $mission['payload']['credit_cap'];
            // Le fournisseur garde un tour « en cours » plusieurs minutes après la
            // réponse finale : le 22/09 le bac à sable hébergé n'en a clos aucun en
            // 12 min, même pour « réponds OK » (sans bac à sable : clos en 9 s). Un
            // fournisseur qui clôture le fait pendant le délai de grâce, que ni la
            // durée ni le budget n'interrompent, seule une demande d'arrêt. Au-delà,
            // le travail est fait et ses livrables sont déjà déposés par l'action
            // dédiée : on arrête le compteur du bac à sable.
            $finishing = ($latest['status'] ?? '') === 'in_progress' && $this->finalAnswerTurn !== null
                && $this->finalAnswerTurn === (string) ($latest['id'] ?? '') && empty($session['required_actions']);
            // Le marqueur suit le tour : il survit à son annulation après la grâce,
            // et tombe dès qu'un nouveau tour commence.
            if ($finishing) { $mission['payload']['finishing_since'] ??= time(); $mission['payload']['finishing_turn'] = (string) $latest['id']; }
            elseif (($mission['payload']['finishing_turn'] ?? null) !== (string) ($latest['id'] ?? '')) { unset($mission['payload']['finishing_since'], $mission['payload']['finishing_turn']); }
            $graceful = $finishing && time() - (int) $mission['payload']['finishing_since'] < (int) $this->profile->get('finishing_grace_seconds', 180);
            // Un tour déjà clos n'a plus rien à interrompre : il se termine
            // normalement, même au-delà de la durée ou de la réserve.
            if (!$requestedStop && $graceful) { $stop = false; $budgetStop = false; }
            // Grâce écoulée sur un travail fini : on arrête le bac à sable qui tourne à vide.
            if ($finishing && !$graceful) {
                // Des prises attendent encore : on arrête le tour qui tourne à vide, pas le travail.
                if ($this->media?->waiting($mission)) { $this->client->events($sid, [['type' => 'agent.session.input.cancel']], $mission['id'] . ':idle:' . ($latest['id'] ?? '')); }
                else { $stop = true; }
            }
            $mission = $this->store->save($mission);
            if ($stop || $budgetStop) {
                $this->client->events($sid, [['type' => 'agent.session.input.cancel']], $mission['id'] . ':cancel:' . ($budgetStop ? $mission['payload']['credit_cap'] : 'stop'));
                $mission['payload']['stop_reason'] = $budgetStop ? 'budget' : 'cancel';
            } else {
                try { $this->billing->maintain($billingWorkspace, $mission); }
                catch (\Throwable $error) {
                    $mission['payload']['cancel_requested'] = true;
                    $mission['payload']['financial_status'] = 'reconciliation';
                    $mission = $this->store->save($mission);
                    $this->client->events($sid, [['type' => 'agent.session.input.cancel']], $mission['id'] . ':reservation-lost');
                    throw $error;
                }
                // Les prises revenues de fal deviennent un message pour l'Agent, envoyé au passage suivant.
                $this->media?->watch($mission);
                foreach ($commands as $command) {
                    if ($command['status'] !== 'pending' || $command['payload']['type'] !== 'message') { continue; }
                    if ($command['owner_id'] !== $mission['owner_id'] && !in_array($command['owner_id'], $mission['payload']['collaborators'] ?? [], true)) {
                        $command['status'] = 'rejected'; $this->store->save($command); continue;
                    }
                    if (!array_key_exists('turn_baseline', $command['payload'])) {
                        $command['payload']['turn_baseline'] = $latest['id'] ?? null;
                        $command = $this->store->save($command);
                    }
                    if (!$this->store->sessionSlot($mission, ...$this->profile->slots())) { return false; }
                    $mission['payload']['awaiting_turn_after'] = $command['payload']['turn_baseline'];
                    $mission['payload']['awaiting_since'] = time();
                    $mission = $this->store->save($mission);
                    $this->client->events($sid, [['type' => 'agent.session.input.message', 'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $command['payload']['text']]]]]]], $command['id']);
                    $command['payload']['follows'] = $this->store->lastLine($mission);
                    $command['status'] = 'done'; $this->store->save($command);
                    // Read the new turn next tick, rather than mistaking an older completed turn for this command.
                    $mission = MissionErrorLimit::clear($mission);
                    $mission['status'] = 'running';
                    $mission['payload']['execution_status'] = 'running';
                    $this->store->save($mission, 'mission.input_sent');
                    $run['next_at'] = time() + (int) $this->profile->get('poll_seconds', 5);
                    $this->store->save($run);
                    return false;
                }
                foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
                    if ($operation['status'] === 'approved' && isset($operation['payload']['key'])) {
                        $this->operations->call($this->store->get($mission['id']), $operation['payload']['name'], $operation['payload']['arguments'], $operation['payload']['key']);
                    }
                    $operation = $this->store->get($operation['id']);
                    if (str_starts_with($operation['payload']['key'] ?? '', 'mcp:') && in_array($operation['status'], ['done', 'failed', 'rejected'], true)
                        && isset($operation['payload']['approved_at'])) {
                        $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'operation-result:' . $operation['id'],
                            ['type' => 'message', 'text' => 'Résultat confirmé de la validation Avatawork : ' . MissionStore::json(['operation_id' => $operation['id'], 'status' => $operation['status'], 'result' => $operation['payload']['result']])], $mission['id']);
                    }
                }
                foreach ($session['required_actions'] ?? [] as $action) {
                    if (($action['type'] ?? '') !== 'function_call') { continue; }
                    $key = $sid . ':' . $action['turn_id'] . ':' . $action['call_id'];
                    $result = $this->operations->call($this->store->get($mission['id']), $action['name'], $action['arguments'], $key);
                    if ($result['status'] === 'approval_required') { $mission['status'] = 'waiting_approval'; continue; }
                    if (in_array($result['status'], ['done', 'failed', 'rejected', 'reconciliation'], true)) {
                        $this->client->events($sid, [['type' => 'agent.session.input.tool_result', 'turn_id' => $action['turn_id'], 'call_id' => $action['call_id'],
                            'success' => $result['status'] === 'done'] + ($result['status'] === 'done'
                                ? ['output' => OperationGateway::told((string) $action['name'], $result)]
                                // La raison du refus voyage avec lui : sans elle,
                                // l'agent retente la même action.
                                : ['error' => 'Avatawork: ' . $result['status'] . (($result['reason'] ?? null) ? ' — ' . $result['reason'] : '')])], hash('sha256', $key));
                    }
                }
            }
            // Tool admissions update the mission's budget revision independently.
            $fresh = $this->store->get($mission['id']);
            // Un budget ajouté pendant ce passage l'emporte sur l'arrêt décidé avec
            // l'ancien plafond. 22/09 (recette) : l'arrêt périmé était réécrit par-dessus
            // l'ajout, et le travail repassait « en attente de budget » une fois fini.
            if ($budgetStop && $engaged < (float) $fresh['payload']['credit_cap']) {
                $budgetStop = false;
                unset($mission['payload']['stop_reason']);
            }
            if ($mission['status'] === 'waiting_approval') { $fresh['status'] = 'waiting_approval'; }
            if (isset($mission['payload']['stop_reason'])) { $fresh['payload']['stop_reason'] = $mission['payload']['stop_reason']; }
            $mission = MissionErrorLimit::clear($fresh);
            // Operations may have completed during this pass. Re-read their persisted
            // costs before settlement rather than using the pre-execution estimate.
            $observed = $this->totalCredits($mission);
            $mission['payload']['observed_credits'] = $observed;
            foreach ($this->client->pages('/agents/sessions/' . $sid . '/artifacts') as $artifact) {
                if (!$this->artifacts->draft($mission, $artifact)) {
                    $this->artifacts->capture($mission, $artifact);
                }
            }
            $terminal = $latest !== null && in_array($latest['status'], ['completed', 'failed', 'cancelled'], true)
                && ($stop || $budgetStop || !isset($mission['payload']['awaiting_turn_after']) || $latest['id'] !== $mission['payload']['awaiting_turn_after']
                    || self::absorbed($latest, $mission['payload'], $session))
                && ($session['status'] ?? '') !== 'in_progress';
            if ($terminal || ($session['status'] ?? '') === 'failed') {
                if ($stop) {
                    foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $op) {
                        if (in_array($op['status'], ['pending', 'waiting_approval', 'approved'], true)) { $op['status'] = 'rejected'; $this->store->save($op); }
                    }
                }
                // Avec un bac à sable hébergé, un appel de fonction lancé dans les
                // premières secondes du tour est refusé par le fournisseur (« no active
                // turn ») sans jamais atteindre Avatawork ; tout le tour est alors perdu.
                // Mesuré le 17/09 : relancé dans un nouveau tour, bac à sable chaud,
                // l'appel passe. On le redemande, deux fois au plus.
                $handled = (int) ($mission['payload']['provider_tool_failures_handled'] ?? 0);
                $retries = (int) ($mission['payload']['provider_tool_retries'] ?? 0);
                if (!$stop && !$budgetStop && count($this->providerToolFailures) > $handled && $retries < 2) {
                    $names = implode(', ', array_unique(array_slice($this->providerToolFailures, $handled)));
                    $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'provider-retry:' . ($retries + 1),
                        ['type' => 'message', 'text' => "Les appels à {$names} ont été refusés par la plateforme avant d'atteindre Avatawork : rien n'a été exécuté. "
                            . "Relance-les maintenant, avec les mêmes arguments si la demande n'a pas changé. Ta réponse finale remplace la précédente."], $mission['id']);
                    $mission['payload']['provider_tool_failures_handled'] = count($this->providerToolFailures);
                    $mission['payload']['provider_tool_retries'] = $retries + 1;
                    $this->store->save($mission, 'mission.provider_tool_retry', ['tools' => $names]);
                    return false;
                }
                $reported = !$stop ? MissionTools::reportedFailure($this->store->all('operation', $mission['workspace_id'], $mission['id']), $mission['payload']['attempt_id'] ?? null) : null;
                // Un livrable annoncé mais jamais déposé reste dans le bac à sable, perdu
                // pour la personne (22/09 : le modèle l'écrivait dans /workspace). On le
                // redemande une fois ; un tour arrêté après sa réponse finale compte.
                $answered = !$stop || ($mission['payload']['finishing_turn'] ?? null) === (string) ($latest['id'] ?? '');
                if (!$requestedStop && !$budgetStop && $reported === null && $answered && empty($mission['payload']['deposit_nudged'])
                    && ($latest['status'] ?? '') !== 'failed' && $this->announcesUndepositedFile($mission)) {
                    // 22/09 (recette) : fichier écrit au terminal, puis « Aucun fichier à déposer »
                    // à la relance générale. Un fichier vu écrit est nommé, sans échappatoire.
                    $written = self::writtenFiles(iterator_to_array($this->store->all('item', $mission['workspace_id'], $mission['id']), false));
                    $this->store->create('command', $mission['workspace_id'], $mission['owner_id'], 'deposit-nudge:' . $mission['id'],
                        ['type' => 'message', 'text' => $written !== []
                            ? "Tu as écrit " . implode(', ', $written) . " dans le terminal : la personne ne le reçoit pas. " . MissionTools::DELIVERABLE
                                . " est une fonction de tes outils, pas une commande du terminal. Appelle-la maintenant pour chaque fichier, avec son nom et son contenu complet, sans refaire le travail. "
                                . "Ta réponse finale remplace la précédente."
                            : "Aucun fichier n'a été déposé dans Avatawork : ce qui reste dans /workspace est perdu pour la personne. "
                                . "Si ce travail devait produire un fichier ou un document, appelle maintenant " . MissionTools::DELIVERABLE
                                . " avec le nom du fichier et son contenu complet, sans refaire le travail. Sinon, réponds seulement : « Aucun fichier à déposer. » "
                                . "Ta réponse finale remplace la précédente."], $mission['id']);
                    $mission['payload']['deposit_nudged'] = true;
                    $this->store->save($mission, 'mission.deposit_nudged');
                    return false;
                }
                $messages = array_filter(iterator_to_array($this->store->all('command', $mission['workspace_id'], $mission['id']), false), fn ($c) => $c['status'] === 'pending' && $c['payload']['type'] === 'message');
                if (!$stop && !$budgetStop && ($messages !== [] || $this->media?->waiting($mission))) { return false; }
                $this->store->releaseSessionSlot($mission);
                $asked = $this->store->all('operation', $mission['workspace_id'], $mission['id']);
                $pending = array_filter(
                    array_map($this->operations->settleIfCut(...), iterator_to_array($asked, false)),
                    static fn (array $op): bool => !in_array($op['status'], ['done', 'failed', 'rejected'], true),
                );
                if ($pending !== []) {
                    $uncertain = array_filter($pending, fn ($op) => in_array($op['status'], ['executing', 'reconciliation'], true));
                    $asking = array_filter($pending, fn ($op) => $op['status'] === 'waiting_answer');
                    // « Ai-je le droit ? » et « laquelle voulez-vous ? » ne sont
                    // pas la même attente, et ne se lisent pas au même endroit.
                    $mission['status'] = $uncertain !== [] ? 'reconciliation' : ($asking !== [] ? 'waiting_user' : 'waiting_approval');
                    if ($asking !== [] && $stop) { $mission['payload']['stop_reason'] = 'question_unanswered'; }
                }
                // Asked to stop, a job at its budget ends instead of waiting for credits (recette 26/09).
                elseif (!$requestedStop && ($budgetStop || ($mission['payload']['stop_reason'] ?? '') === 'budget')) { $mission['status'] = 'waiting_budget'; }
                else {
                    if (($session['status'] ?? '') !== 'in_progress' && $observed !== null) {
                        $recovered = (new MissionRecovery($this->store, $this->access, $this->profile))->recover($mission);
                        if ($recovered !== null) { $mission = $recovered; return false; }
                    }
                    if ($reported !== null) {
                        $mission['payload']['error'] = $reported['status'] === 'blocked' ? 'agent_blocked' : 'agent_failed';
                        $mission['payload']['failure_reason'] = $reported['reason'];
                        $mission['payload']['reported_status'] = $reported['status'];
                    }
                    // Un tour arrêté après sa réponse finale a fait son travail.
                    $done = !$requestedStop && $reported === null && ($mission['payload']['finishing_turn'] ?? null) === (string) ($latest['id'] ?? '');
                    $mission['status'] = $done ? 'succeeded' : ($requestedStop || ($stop && ($latest['status'] ?? '') !== 'completed') ? 'cancelled' : ($reported !== null ? 'failed' : match ($latest['status'] ?? 'failed') { 'completed' => 'succeeded', 'cancelled' => 'cancelled', default => 'failed' }));
                    if ($observed !== null) {
                        $this->finish($mission, $run, $observed);
                        return true;
                    }
                    $mission['payload']['execution_status'] = $mission['status'];
                    $mission['payload']['finished_at'] ??= time();
                    MissionRetention::schedule($this->store, $mission);
                    $mission['payload']['financial_status'] = 'reconciliation';
                    $mission['status'] = 'reconciliation';
                    // Preserve the actionable provider refusal while keeping the cost unresolved.
                    $mission['payload']['error'] = ($latest['error']['code'] ?? null) === 'usage_limit_exceeded'
                        ? 'usage_limit_exceeded' : 'usage_pending';
                }
            } elseif ($mission['status'] !== 'waiting_approval') {
                $asking = array_filter(iterator_to_array($this->store->all('operation', $mission['workspace_id'], $mission['id']), false),
                    fn ($op) => $op['status'] === 'waiting_answer');
                // Un tour « waiting » attend un outil, pas la personne : le 17/09, une
                // demande en « Décider pour moi » affichait « votre réponse est attendue »
                // 80 s durant, sans rien demander à personne. Seule une question ouverte l'attend.
                $mission['status'] = $asking !== [] ? 'waiting_user' : 'running';
            }
            if ($mission['status'] !== 'reconciliation') { $mission['payload']['execution_status'] = $mission['status']; }
            // Le temps passé à attendre un accord ou une réponse n'est pas du travail :
            // il ne compte pas dans la durée maximale (17/09 : dix minutes d'absence
            // arrêtaient la demande). Le bac à sable, lui, a sa propre limite d'inactivité.
            if (in_array($mission['status'], ['waiting_approval', 'waiting_user'], true)) {
                $mission['payload']['waiting_since'] ??= time();
            } elseif (isset($mission['payload']['waiting_since'])) {
                $mission['payload']['waited_seconds'] = (int) ($mission['payload']['waited_seconds'] ?? 0) + max(0, time() - (int) $mission['payload']['waiting_since']);
                unset($mission['payload']['waiting_since']);
            }
            $this->store->save($mission, 'mission.updated', ['status' => $mission['status'], 'observed_credits' => $observed]);
            $run['next_at'] = time() + (int) $this->profile->get('poll_seconds', 5); $this->store->save($run);
            return false;
        } catch (\Throwable $error) {
            if (isset($mission)) {
                $fresh = $this->store->get($mission['id']);
                $reason = MissionErrorLimit::reason($error);
                $max = (int) $this->profile->get('max_repeated_errors', MissionErrorLimit::DEFAULT_MAX_ATTEMPTS);
                $tracked = MissionErrorLimit::track($fresh, $reason, $max);
                $fresh = $tracked['mission'];
                $fresh['payload']['error'] = $reason;
                $fresh['payload']['error_detail'] = $error instanceof MissionException && $error->detail !== null ? $error->detail
                    : mb_substr($error::class . ': ' . $error->getMessage() . ' @ ' . basename($error->getFile()) . ':' . $error->getLine(), 0, 1000);
                if ($tracked['stopped'] && isset($run)) {
                    $fresh['status'] = 'failed';
                    $cost = empty($fresh['payload']['session_id']) ? ((new MissionAttempts($this->store))->previousCost($fresh) ?? 0.0) : null;
                    if ($cost !== null) {
                        $this->finish($fresh, $run, $cost);
                        return true;
                    }
                    $this->store->releaseSessionSlot($fresh);
                    $fresh['payload']['execution_status'] = 'failed';
                    $fresh['payload']['financial_status'] = 'reconciliation';
                    $fresh['payload']['finished_at'] = time();
                    $this->store->save($fresh, 'mission.finished', ['status' => 'failed']);
                    MissionRetention::schedule($this->store, $fresh);
                    $this->store->create('trigger_event', $fresh['workspace_id'], $fresh['owner_id'], $fresh['id'] . ':finished',
                        ['type' => 'mission.failed', 'triggered' => ($fresh['payload']['created_by_trigger'] ?? 'manual') !== 'manual'], $fresh['id']);
                    $run['status'] = 'done'; $this->store->save($run);
                    return true;
                }
                $fresh['status'] = 'reconciliation';
                $this->store->save($fresh, 'mission.reconciliation', ['reason' => $fresh['payload']['error']]);
            }
            return false;
        } finally {
            try { if (isset($mission)) { (new MissionAttempts($this->store))->snapshot($this->store->get($mission['id'])); } }
            finally { $this->store->release($runId, $token); }
        }
    }

    /**
     * A message sent while a turn runs (or before the first one starts) is
     * folded into that turn: no new turn follows, and waiting for one kept
     * the mission "running" for good (recette 26/09). The awaited turn ended
     * after the message went out, and the session stayed idle long enough for
     * a queued turn to have shown: the message has been answered.
     */
    private static function absorbed(array $turn, array $payload, array $session): bool
    {
        $completed = (int) ($turn['completed_at'] ?? 0);
        return $completed > 0 && ($turn['status'] ?? '') === 'completed' && ($session['status'] ?? '') === 'idle'
            && $completed >= (int) ($payload['awaiting_since'] ?? 0) && time() - $completed >= 20;
    }

    /** Durée de travail de la tentative, sans le temps passé à attendre la personne. */
    public static function activeSeconds(array $mission, ?int $now = null): int
    {
        $now ??= time();
        // Le temps passé dans la file (une autre demande occupe la place) n'est pas du travail : le compteur
        // part à l'ouverture de la session. Le 25/09, 5 min de file ont fait passer un travail fini pour annulé.
        if (empty($mission['payload']['session_creation_started']) && empty($mission['payload']['session_id'])) { return 0; }
        $waiting = isset($mission['payload']['waiting_since']) ? max(0, $now - (int) $mission['payload']['waiting_since']) : 0;
        // Waiting for its takes is not work either (t15): a film of 30 shots waited out its time for fal.
        $generating = isset($mission['payload']['generation_wait_since']) ? max(0, $now - (int) $mission['payload']['generation_wait_since']) : 0;
        return $now - (int) ($mission['payload']['attempt_started_at'] ?? $mission['created_at']) - (int) ($mission['payload']['waited_seconds'] ?? 0) - $waiting
            - (int) ($mission['payload']['generation_waited_seconds'] ?? 0) - $generating;
    }

    /** The work's time limit: the platform's, or longer for the production tier chosen at the brief (t15). */
    public static function maxSeconds(array $mission, int $platform): int
    {
        return max($platform, (int) (MissionMedia::TIERS[$mission['payload']['tier'] ?? '']['max_seconds'] ?? 0));
    }

    /** The time an Agent sits idle for its generations or its render, counted apart from its working time (t15). */
    public static function generationWait(array $payload, bool $waiting, ?int $now = null): array
    {
        $now ??= time();
        if ($waiting) { $payload['generation_wait_since'] ??= $now; return $payload; }
        if (isset($payload['generation_wait_since'])) {
            $payload['generation_waited_seconds'] = (int) ($payload['generation_waited_seconds'] ?? 0) + max(0, $now - (int) $payload['generation_wait_since']);
            unset($payload['generation_wait_since']);
        }
        return $payload;
    }

    private ?float $currentProviderCredits = null;
    /** Le tour dont la réponse finale est déjà écrite, relu à chaque passage. */
    private ?string $finalAnswerTurn = null;
    /** @var array<string,string> appels de fonction refusés par le fournisseur (call_id => nom), relus à chaque passage */
    private array $providerToolFailures = [];
    /** @var array<string,string> */
    private array $callNames = [];
    /** @var array{web_search_calls:int,sandbox_minutes:int}|null */
    private ?array $nativeMeasure = null;
    /** @var array<string, ?string> */
    private array $turnAgents = [];

    private function usage(array $mission, array $turns, float &$known): ?float
    {
        if ($turns === []) { return null; }
        $rates = $mission['payload']['configuration']['profile']['credits'];
        $total = 0.0;
        $complete = true;
        $seen = [];
        $this->turnAgents = [];
        $this->finalAnswerTurn = null;
        if (($mission['payload']['configuration']['profile']['multi_agent']['enabled'] ?? false) === true) {
            $sid = $this->client->id($mission['payload']['session_id']);
            foreach ($this->client->pages('/agents/sessions/' . $sid . '/subagents') as $sub) {
                $record = $this->store->create('subagent', $mission['workspace_id'], $mission['owner_id'], $sid . ':' . $sub['id'], [], $mission['id']);
                $record['payload'] = array_intersect_key($sub, array_flip(['id', 'name', 'status'])); $this->store->save($record);
                foreach ($this->client->pages('/agents/sessions/' . $sid . '/subagents/' . $this->client->id($sub['id']) . '/turns') as $turn) { $turn['subagent_id'] = $sub['id']; $turns[] = $turn; }
            }
        }
        foreach ($turns as $turn) {
            if (isset($seen[$turn['id']])) { continue; }
            $seen[$turn['id']] = true;
            $this->turnAgents[(string) $turn['id']] = isset($turn['subagent_id']) ? (string) $turn['subagent_id'] : null;
            $turnModel = $turn['model'] ?? $mission['payload']['configuration']['model'];
            $turnRates = $turnModel === $mission['payload']['configuration']['model'] ? $rates : ($mission['payload']['configuration']['profile']['subagent_credits'][$turnModel] ?? null);
            if ($turnRates === null) { $complete = false; continue; }
            $quote = MissionBilling::quote($turn['usage'] ?? null, $turnRates);
            $usage = $this->store->create('usage', $mission['workspace_id'], $mission['owner_id'], ($mission['payload']['attempt_id'] ?? 'first') . ':' . $turn['id'], [], $mission['id']);
            $usage['payload'] = ['attempt_id' => $mission['payload']['attempt_id'] ?? null, 'turn_id' => $turn['id'], 'model' => $turnModel, 'subagent_id' => $turn['subagent_id'] ?? null,
                'usage' => array_intersect_key($turn['usage'] ?? [], array_flip(['input_tokens', 'output_tokens', 'input_tokens_details', 'output_tokens_details'])), 'credits' => $quote];
            $usage['status'] = $quote === null ? 'pending' : 'observed'; $this->store->save($usage);
            if ($quote === null) { $complete = false; continue; }
            $total += $quote;
        }
        $known = $total;
        $this->captureItems($mission, $this->client->id($mission['payload']['session_id']));
        // Le fournisseur ne détaille ni les appels d'outils natifs ni le temps
        // de conteneur : on les mesure ici, aux tarifs publiés de la capacité.
        // Une correction manuelle (administration) l'emporte sur la mesure.
        $p = $mission['payload']['configuration']['profile'];
        $container = ($p['environment']['type'] ?? 'none') === 'openai_hosted';
        $this->nativeMeasure = null;
        if ($container || ($p['native_tools'] ?? []) !== []) {
            $native = $mission['payload']['native_credits'] ?? null;
            if ($native === null) {
                $calls = 0;
                foreach ($this->store->all('item', $mission['workspace_id'], $mission['id']) as $row) {
                    if (($row['payload']['item']['type'] ?? '') === 'web_search_call') { ++$calls; }
                }
                $started = (int) ($mission['payload']['attempt_started_at'] ?? $mission['created_at']);
                // Temps réel : pendant l'attente d'un accord le bac à sable reste ouvert,
                // et l'attente ne compte plus dans la durée maximale. Mais un tour clos
                // arrête le compteur : le 22/09, une demande finie voyait sa facture
                // grossir à chaque passage, jusqu'à se croire à court de budget.
                $last = $turns[array_key_last($turns)];
                $ended = ($last['status'] ?? '') === 'in_progress' || empty($last['completed_at']) ? time() : (int) $last['completed_at'];
                $seconds = max(0, $ended - $started);
                // ponytail: 5 minutes = le minimum facturé par session de conteneur.
                $minutes = $container ? max(5, (int) ceil($seconds / 60)) : 0;
                $native = $calls * (float) ($rates['web_search'] ?? 0) + $minutes * (float) ($rates['sandbox'] ?? 0);
                $this->nativeMeasure = ['web_search_calls' => $calls, 'sandbox_minutes' => $minutes];
            }
            $total += $native; $known += $native;
        }
        $this->currentProviderCredits = $complete ? $total : null;
        $previous = (new MissionAttempts($this->store))->previousCost($mission);
        if ($previous === null) { $complete = false; } else { $total += $previous; $known += $previous; }
        return $complete ? $this->totalCredits($mission) : null;
    }
    private function totalCredits(array $mission): ?float
    {
        $previous = (new MissionAttempts($this->store))->previousCost($mission);
        if ($this->currentProviderCredits === null || $previous === null) { return null; }
        // La relecture automatique est du travail fait pour cette demande :
        // elle se facture avec elle, refus compris.
        $total = $this->currentProviderCredits + $previous + (float) ($mission['payload']['review_credits'] ?? 0);
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            if ($operation['status'] === 'rejected') { continue; }
            // Un appel refusé ou tombé sans résultat n'a rien produit à facturer. Sans
            // cette règle, un seul échec d'outil laissait la demande en « usage_pending »
            // pour toujours (vu le 17/09 sur une lecture et une écriture refusées).
            if ($operation['status'] === 'failed' && ($operation['payload']['result'] ?? null) === null) { continue; }
            $credits = $operation['payload']['result']['credits'] ?? null;
            if (!in_array($operation['status'], ['done', 'failed'], true) || !is_numeric($credits)
                || !is_finite((float) $credits) || $credits < 0) { return null; }
            $total += (float) $credits;
        }
        return $total;
    }
    /** Les fichiers que les commandes de l'Agent ont écrits dans /workspace (redirection ou tee). */
    public static function writtenFiles(array $rows): array
    {
        $files = [];
        foreach ($rows as $row) {
            $item = $row['payload']['item'] ?? [];
            if (($item['type'] ?? '') !== 'command_execution') { continue; }
            preg_match_all('~(?:>>?|\btee\s+(?:-a\s+)?)\s*[\'"]?(/workspace/[\w./-]+\.\w+)~u', (string) ($item['command'] ?? ''), $m);
            foreach ($m[1] as $path) { if (!str_starts_with($path, '/workspace/inputs/')) { $files[$path] = true; } }
        }
        return array_keys($files);
    }

    /** La demande ou l'Agent parlent d'un fichier, et aucun livrable n'est arrivé. */
    private function announcesUndepositedFile(array $mission): bool
    {
        foreach ($this->store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
            // La réponse elle-même est rangée comme texte ; seul un fichier (path) est un livrable.
            if ($artifact['status'] === 'done' && isset($artifact['payload']['path'])) { return false; }
        }
        // 22/09 (recette) : la réponse finale disait seulement « voici la synthèse au
        // format Markdown » ; « livrable » n'était que dans les messages d'avancement.
        $said = (string) ($mission['payload']['prompt'] ?? '');
        foreach ($this->store->all('item', $mission['workspace_id'], $mission['id']) as $row) {
            $item = $row['payload']['item'] ?? [];
            if (($item['type'] ?? '') !== 'message' || ($item['role'] ?? '') !== 'assistant') { continue; }
            foreach ($item['content'] ?? [] as $part) { if (($part['type'] ?? '') === 'output_text') { $said .= "\n" . $part['text']; } }
        }
        // ponytail: repérage par mots ; un faux positif coûte une relance, un faux négatif un fichier perdu.
        return (bool) preg_match('~/workspace|\.(md|txt|pdf|docx|xlsx|csv|json|html|pptx)\b|livrable|fichier|markdown|dépos|document|deliverable|\bfile\b~iu', $said);
    }

    private function captureItems(array $mission, string $sid): void
    {
        foreach ($this->client->pages('/agents/sessions/' . $sid . '/items', ['order' => 'asc']) as $item) {
            if (!isset($item['subagent_id']) && isset($item['turn_id']) && array_key_exists((string) $item['turn_id'], $this->turnAgents)) {
                $item['subagent_id'] = $this->turnAgents[(string) $item['turn_id']];
            }
            // A workspace connection reads by its own name in the thread.
            if (($item['type'] ?? '') === 'mcp_call') { $item['server_label'] = ClaudeMissionRunner::serverLabel($mission, (string) ($item['server_label'] ?? ''), (string) ($item['server_label'] ?? ''));
                $item['label'] = ClaudeMissionRunner::toolLabel($mission, (string) ($item['name'] ?? '')); }
            $row = $this->store->create('item', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':' . $item['id'], ['item' => $item], $mission['id']);
            // Un appel de fonction refusé par le fournisseur lui-même n'atteint jamais
            // Avatawork (vu le 17/09 : « The managed agent session has no active turn »,
            // une fois sur deux) : la demande finit « réussie » sans l'écriture voulue.
            // L'exploitation doit pouvoir le compter.
            if (($item['type'] ?? '') === 'function_call') { $this->callNames[(string) ($item['call_id'] ?? '')] = (string) ($item['name'] ?? ''); }
            if (($item['type'] ?? '') === 'function_call_output' && ($item['status'] ?? '') === 'failed' && str_starts_with((string) ($item['error'] ?? ''), 'tool call error:')) {
                $callId = (string) ($item['call_id'] ?? '');
                $this->providerToolFailures[$callId] = ($this->callNames[$callId] ?? '') ?: 'une action';
            }
            if ($row['payload']['item'] !== $item) { $row['payload']['item'] = $item; $this->store->save($row); }
            if (!empty($item['subagent_id'])) {
                $subagent = $this->store->byKey('subagent', $mission['workspace_id'], $sid . ':' . $item['subagent_id']);
                if ($subagent && empty($subagent['payload']['result_available'])) {
                    $subagent['payload']['result_available'] = true;
                    $subagent['payload']['details_from_saved_items'] = true;
                    $this->store->save($subagent);
                }
            }
            // Un message d'avancement (« je vais d'abord lire… ») n'est pas un
            // livrable : seul le texte de réponse rejoint la bibliothèque. Sans
            // ce filtre, une demande rangeait un document par étape.
            if (($item['type'] ?? '') === 'message' && ($item['phase'] ?? null) === 'final_answer' && isset($item['turn_id'])) { $this->finalAnswerTurn = (string) $item['turn_id']; }
            if (($item['role'] ?? '') === 'assistant' && ($item['status'] ?? '') === 'completed' && ($item['phase'] ?? null) !== 'commentary') {
                $text = '';
                foreach ($item['content'] ?? [] as $part) { if (($part['type'] ?? '') === 'output_text') { $text .= $part['text']; } }
                if ($text !== '') { $this->artifacts->text($mission, $item['id'], $text); }
            }
        }
    }
    private function finish(array $mission, array $run, float $observed): void
    {
        $this->store->releaseSessionSlot($mission);
        [$workspace] = $this->access->identities($mission, false);
        $mission['payload']['charged_credits'] = $this->billing->settle($workspace, $mission, $observed);
        $mission['payload']['financial_status'] = 'settled';
        if (($mission['payload']['error'] ?? null) === 'usage_pending') { unset($mission['payload']['error']); }
        $mission['payload']['execution_status'] = $mission['status'];
        $mission['payload']['observed_credits'] = $observed;
        $mission['payload']['absorbed_credits'] = max(0, $observed - $mission['payload']['charged_credits'] + (float) ($mission['payload']['refunded_credits'] ?? 0));
        $mission['payload']['finished_at'] = time();
        (new MissionMandates($this->store))->settle($mission);
        $mission = $this->store->save($mission, 'mission.finished', ['status' => $mission['status']]);
        // Une demande finie ne laisse pas d'ordres en suspens : l'arrêt a eu lieu,
        // un message arrivé trop tard n'a jamais été transmis et le dit.
        foreach ($this->store->all('command', $mission['workspace_id'], $mission['id']) as $command) {
            if ($command['status'] !== 'pending') { continue; }
            $command['status'] = in_array($command['payload']['type'] ?? '', ['cancel', 'delete'], true) ? 'done' : 'rejected';
            $this->store->save($command);
        }
        // Une session ouverte garde son bac à sable (4 Go) en vie une heure après le
        // dernier tour, facturée : 16-17/09, ~$76 de conteneurs pour 123 sessions.
        // Les livrables sont copiés et le coût connu ; une reprise ouvre une nouvelle
        // session. Fichiers et coffres restent à la conservation « provider ».
        if (!empty($mission['payload']['session_id'])) {
            try { (new \AgentWork\Infrastructure\OpenAi\SessionProvider($this->client))->deleteSession($mission['payload']['session_id']); }
            catch (\Throwable) { /* le bac à sable s'éteindra seul au bout d'une heure */ }
        }
        foreach ($this->store->all('provider_session', 'provider', $mission['id']) as $session) {
            if ($session['status'] === 'active') { $session['status'] = 'idle'; $this->store->save($session); }
        }
        MissionRetention::schedule($this->store, $mission);
        $this->store->create('trigger_event', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':finished',
            ['type' => 'mission.' . $mission['status'], 'triggered' => $mission['payload']['created_by_trigger'] !== 'manual'], $mission['id']);
        $run['status'] = 'done'; $this->store->save($run);
    }
}
