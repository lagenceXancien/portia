<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\{AuthorizationMode, MissionException, Provider};
use AgentWork\Infrastructure\Anthropic\{ManagedAgentsClient, SessionConfiguration, SessionProvider, Profile, Outbox, Usage, EventHistory};
use AgentWork\Infrastructure\Anthropic\{Connections, DreamExecution, SessionContinuation};
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Claude event semantics remain separate from OpenAI turns. Temporal still calls one bounded tick. */
final class ClaudeMissionRunner
{
    public function __construct(
        private MissionStore $store,
        private RuntimeProfile $runtime,
        private MissionAccess $access,
        private ManagedAgentsClient $client,
        private SessionConfiguration $configuration,
        private SessionProvider $provider,
        private Outbox $outbox,
        private OperationGateway $operations,
        private MissionArtifacts $artifacts,
        #[Inject(MissionBilling::class)] private MissionBillingInterface $billing,
        private ?DreamExecution $dreams = null,
        private ?AgentMemories $memories = null,
        private ?Connections $connections = null,
        private ?MissionMedia $media = null,
        private ?LocaleTranslator $locales = null,
        private ?SessionContinuation $continuation = null,
        #[Inject(MissionApprovalReviewer::class)] private ?MissionApprovalReviewerInterface $reviewer = null,
    ) {
    }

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
    /** How long the sandbox's files are waited for: they show one to three seconds after the turn (measured 24/12). */
    private const SETTLING = 6;
    /** Said once, in its own session, to an Agent that handed back without its film (t25). */
    private const DELIVER = 'Tu as rendu la main sans remettre le film : des plans sont produits, mais aucun film n’a été déposé. '
        . 'Si rien ne t’en empêche, termine le montage et remets le film. Si un outil t’a été refusé, réessaie-le : le budget a pu être étendu depuis. '
        . 'S’il te faut une réponse de la personne, pose-la avec ask_user. Si tu ne peux vraiment pas finir, dis précisément ce qui bloque et ce qu’il faudrait.';
    private const REVIEW = 'Avant de rendre la main : le film remis (take_id %s) n’a pas été visionné, ou il l’a été avec des défauts et pas revu. '
        . 'Regarde-le avec review_cut. S’il reste un défaut, corrige le plan, remonte, remets le nouveau film et revois-le ; '
        . 'après deux visionnages, livre en citant ce qui reste dans la note de livraison.';
    private const PROOFREAD = "Une relecture séparée de ce que tu remets a relevé ceci :\n- %s\n\n"
        . 'Vérifie chaque point : elle peut se tromper. Corrige ce qui est juste dans le document existant et '
        . 'remets-le. Puis redonne ta réponse entière et à jour, celle que la personne lira, sans parler de '
        . 'cette relecture.';
    private const REFUSED = 'The AI model’s safety rules stopped this work. What it already made is kept. '
        . 'Rephrase your request, then start again.';
    private const LAST_TURN = 'Le budget de ce travail est atteint : c’est ton dernier tour. Sans nouvelle recherche, '
        . 'remets ce qui est déjà utilisable, puis réponds : ce que tu as trouvé ou fait, où tu t’es arrêté, et ce qui '
        . 'reste à vérifier ou à faire.';
    private const GOES_ON = 'Il y a de nouveau des crédits pour ce travail : reprends là où tu t’es arrêté et termine '
        . 'ce qui était demandé.';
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
        $alive = function () use ($runId, $lease): void {
            $this->store->renewLease($runId, $lease, self::LEASE_SECONDS);
            self::heartbeat();
        };
        $this->client->guard($alive);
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
                $mission['status'] = 'running';
                unset($mission['payload']['error']);
                $mission = $this->store->save($mission);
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
            if (empty($mission['payload']['session_id'])) {
                if ($stop) { $total = $this->total($mission, 0.0); if ($total === null) { throw new MissionException('usage_pending'); } return $this->finish($mission, $run, 'cancelled', $total); }
                if (isset($mission['payload']['pause']) && empty($mission['payload']['session_creation_started'])) {
                    return $this->waiting($mission, $run, MissionPause::STATUS);
                }
                $opened = $this->open($mission, $run, $workspace);
                if ($opened === null) {
                    return false;
                }
                $mission = $opened;
            }
            $base = $mission['payload']['session_base'] ?? [];
            if (!$stop && $base !== [] && empty($base['prepared'])) {
                $mission = $this->continuation->prepare($mission);
                if (empty($mission['payload']['session_id'])) {
                    return $this->schedule($run);
                }
                $base = $mission['payload']['session_base'];
            }
            // Reprise dans la même session (t25) : elle reprend une place comme une session neuve.
            $starts = !$stop && $mission['status'] === 'queued' && !isset($mission['payload']['pause']);
            if ($starts && !$this->slot($mission)) {
                return false;
            }
            $sid = $mission['payload']['session_id'];
            $this->store->create('provider_session', 'provider', $mission['owner_id'], Provider::resourceKey(Provider::ANTHROPIC, $sid),
                ['provider' => Provider::ANTHROPIC, 'session_id' => $sid], $mission['id'], 'active');
            $session = $this->provider->session($sid);
            $history = new EventHistory($this->store, $this->client);
            $events = $history->read($mission);
            $session = $this->provider->session($sid);
            $unheard = self::unheard($mission, $events);
            $session['stop_reason'] = EventHistory::stopReason($events, $unheard);
            $indexed = $this->follow($mission, $events, ($session['stop_reason']['type'] ?? '') === 'end_turn');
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
                    // Nor is a collaborator of an earlier work a member of this one's.
                    if (in_array($thread['id'], $base['threads'] ?? [], true)) {
                        continue;
                    }
                    $row = $this->store->create('subagent', $mission['workspace_id'], $mission['owner_id'], $sid . ':' . $thread['id'], [], $mission['id']);
                    $row['payload'] = [
                        'id' => $thread['id'],
                        'name' => self::helperName($thread['agent'] ?? [], $labels),
                        'parent_thread_id' => $thread['parent_thread_id'] ?? null,
                        'status' => $thread['status'] ?? 'unknown',
                        'result_available' => ($thread['status'] ?? '') === 'idle',
                        'model' => $thread['agent']['model']['id'] ?? $thread['agent']['model'] ?? null,
                    ];
                    $this->store->save($row);
                    foreach (self::withResults($history->read($mission, $thread['id'])) as $event) {
                        $event['session_thread_id'] = $thread['id']; $indexed[$event['id']] = $event; $this->capture($mission, $event);
                    }
                }
            }
            $usage = $session['usage'] ?? null;
            $rates = $mission['payload']['configuration']['profile']['credits'];
            $current = $team !== [] && !isset($usage['list_cost'])
                ? null : Usage::since($usage, $base['usage'] ?? null, $rates);
            $mission = $this->store->get($mission['id']);
            $mission['payload'] = self::weighed(self::afterCompaction($mission['payload'], $events), $events);
            // The outcomes of the works before were theirs.
            $evaluations = $session['outcome_evaluations'] ?? [];
            $session['outcome_evaluations'] = array_slice($evaluations, $base['outcomes'] ?? 0);
            $current = ProviderCostReconciliation::quote($mission, $current);
            $mission['payload']['current_provider_credits'] = $current;
            $mission['payload']['provider_execution_status'] = $session['status'] ?? 'unknown';
            $mission['payload']['provider_usage'] = $usage;
            $mission['payload']['outcome_evaluations'] = $session['outcome_evaluations'];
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
                $this->closeTurn($mission, $session);
                foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $op) {
                    $op = $this->operations->settleIfCut($op);
                    if (in_array($op['status'], ['pending', 'waiting_approval', 'approved', 'waiting_answer'], true)) { $op['status'] = 'rejected'; $this->store->save($op); }
                }
            } else {
                $this->billing->maintain($workspace, $mission);
                $held = isset($mission['payload']['pause']) ? $this->hold($mission, $session, $unheard) : null;
                if ($held !== null) {
                    return $this->waiting($mission, $run, $held);
                }
                if (isset($mission['payload']['session_mode'])) {
                    $ready = $this->inItsMode($mission, $session);
                    if ($ready === null) {
                        return $this->waiting($mission, $run, 'running');
                    }
                    $mission = $ready;
                }
                $blocked = false;
                [$answers, $confirmed, $opened] = [[], [], []];
                foreach ($session['stop_reason']['event_ids'] ?? [] as $id) {
                    $event = $indexed[$id] ?? null;
                    if (!$event) { throw new MissionException('provider_action_event_missing'); }
                    if (($event['type'] ?? '') === 'agent.custom_tool_use') {
                        $current = $this->store->get($mission['id']);
                        $key = 'claude:' . $sid . ':' . $id;
                        $result = $this->operations->call($current, $event['name'], $event['input'], $key);
                        // Its answer leaves with the others': long ones in a row must not look like a dead engine.
                        $alive();
                        // One whose outcome is unknown goes back too: its Agent looks, instead of a work held for ever.
                        if (in_array($result['status'], ['pending', 'approval_required', 'answer_required'], true)) {
                            $blocked = true;
                            continue;
                        }
                        if (!$this->slot($mission)) {
                            return $this->schedule($run);
                        }
                        $told = OperationGateway::told((string) $event['name'], $result);
                        $answers['result:' . $id] = [
                            'type' => 'user.custom_tool_result',
                            'custom_tool_use_id' => $id,
                            'content' => [['type' => 'text', 'text' => $told]],
                        ] + ($result['status'] === 'done' ? [] : ['is_error' => true]);
                        if ($event['name'] === MissionTools::OPEN && $result['status'] === 'done') {
                            $opened['result:' . $id] = (string) $event['input']['id'];
                        }
                    } elseif (in_array($event['type'] ?? '', ['agent.tool_use', 'agent.mcp_tool_use'], true) && ($event['evaluated_permission'] ?? '') === 'ask') {
                        $op = $this->nativeRequest($mission, $event);
                        if (!in_array($op['status'], ['approved', 'rejected', 'done'], true)) {
                            $blocked = true;
                        } elseif ($op['status'] !== 'done') {
                            if (!$this->slot($mission)) {
                                return $this->schedule($run);
                            }
                            $why = $op['status'] === 'rejected' ? $op['payload']['refusal_reason'] ?? null : null;
                            $answers['confirmation:' . $id] = [
                                'type' => 'user.tool_confirmation',
                                'tool_use_id' => $id,
                                'result' => $op['status'] === 'approved' ? 'allow' : 'deny',
                            ] + (empty($why) ? [] : ['deny_message' => $why]);
                            $confirmed[] = $op;
                        }
                    }
                }
                if ($answers !== []) {
                    $this->outbox->sendAll($mission, $this->bring($mission, $opened, $answers));
                }
                foreach ($confirmed as $op) {
                    $op['status'] = 'done';
                    $op['payload']['result'] = ['credits' => 0, 'confirmation_sent' => true];
                    $this->store->save($op);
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
                if ($answers !== [] && !$blocked) {
                    return $this->waiting($mission, $run, 'running');
                }
                // A question waits for the person's answer, not for an approval (recette 26/09:
                // ask_user showed as "needs your approval" under a questions card).
                if ($blocked) {
                    return $this->waiting($mission, $run, $this->awaited($mission) ?? 'running');
                }
                // One the engine gave up on hears nothing more.
                $unread = ($session['status'] ?? '') === 'terminated' ? [] : $this->unread($mission);
                $consumed = $usage['list_cost']['amount'] ?? null;
                $limit = $session['budget']['max_list_cost']['amount'] ?? null;
                // A turn that ended right at its budget cannot be followed by a message either.
                $spent = $ended && $unread !== []
                    && $consumed !== null && $limit !== null && (int) $consumed >= (int) $limit;
                if ($spent || ($session['stop_reason']['type'] ?? '') === 'budget_reached') {
                    $reached = $consumed === null || $limit === null ? null : max((int) $consumed, (int) $limit);
                    if ($reached !== null) {
                        $mission = $this->extendBudget($workspace, $mission, $reached);
                    }
                    if ($reached !== null && Profile::ceiling($mission) > $reached) {
                        // Setting an absolute budget is reconciled against GET before retrying a lost response.
                        if (!$this->slot($mission)) {
                            return $this->schedule($run);
                        }
                        $this->client->request('POST', '/sessions/' . $sid, ['budget' => Profile::budget($mission)]);
                        return $this->waiting($mission, $run, 'running');
                    }
                    // Nothing was cut in a turn that ended by itself: only the message behind it waits for budget.
                    if (!$spent && $consumed !== null && empty($mission['payload']['final_turn'])) {
                        $this->giveLastTurn($mission, $session, (int) $consumed);

                        return $this->waiting($mission, $run, 'running');
                    }
                    // Un film écrit juste avant le plafond se livre sans attendre « Arrêter » (23/09).
                    // À chaque passage : la sortie apparaît chez Anthropic quelques secondes après l'arrêt.
                    $this->collect($mission, $sid);
                    if ($spent) {
                        $this->keepAnswer($mission, $events);
                    }

                    return $this->waiting($mission, $run, 'waiting_budget');
                }
                // Its last turn given, a work someone follows goes on with more budget; any other ends there.
                if ($ended && !$refused && $consumed !== null && !empty($mission['payload']['final_turn'])
                    && MissionContext::watched($mission)) {
                    $mission = $this->extendBudget($workspace, $mission, (int) $consumed);
                    if (Profile::ceiling($mission) <= (int) $consumed) {
                        $this->collect($mission, $sid);
                        $this->keepAnswer($mission, $events);

                        return $this->waiting($mission, $run, 'waiting_budget');
                    }
                    if (!$this->slot($mission)) {
                        return $this->schedule($run);
                    }
                    $this->goOnAfterLastTurn($mission, $unread);

                    return $this->waiting($mission, $run, 'running');
                }
                if ($unread !== []) {
                    // Read again after them: a mode chosen along with a message holds before the message is heard.
                    $mission = $this->store->get($mission['id']);
                    if (AuthorizationMode::cutsShort($mission['payload'])) {
                        return $this->waiting($mission, $run, 'running');
                    }
                    if (!$this->slot($mission)) {
                        return $this->schedule($run);
                    }
                    foreach ($unread as $command) {
                        $mission = $this->say($mission, $command, $session);
                    }

                    return $this->waiting($mission, $run, 'running');
                }
            }
            $terminal = $stop || $ended || ($session['status'] ?? '') === 'terminated';
            if (!$terminal) { return $this->waiting($mission, $run, 'running'); }
            if (!$stop && !$refused && ($session['status'] ?? '') !== 'terminated') {
                foreach ($session['outcome_evaluations'] as $evaluation) {
                    if (!in_array($evaluation['result'] ?? '', ['satisfied', 'max_iterations_reached', 'failed', 'interrupted'], true)) { return $this->waiting($mission, $run, 'running'); }
                }
            }
            // Un tour fini en attendant ses prises n'est pas un travail fini.
            if (!$stop && $this->media?->waiting($mission)) { return $this->waiting($mission, $run, 'running'); }
            $awaited = $this->awaited($mission);
            if ($awaited !== null) {
                return $this->waiting($mission, $run, $awaited);
            }
            if (($mission['payload']['configuration']['profile']['environment']['type'] ?? '') === 'anthropic_self_hosted' && empty($mission['payload']['worker_outputs_complete'])) { return $this->waiting($mission, $run, 'reconciliation'); }
            $this->collect($mission, $sid);
            // What the sandbox wrote shows one to three seconds after the end of the turn: a second collection pass. A
            // work that wrote nothing there ends at once: the person was kept 20 s on an answer already given (23/12).
            if (!isset($mission['payload']['claude_outputs_after']) && self::usedSandbox($indexed)) {
                $mission['payload']['claude_outputs_after'] = time() + self::SETTLING;
                if ($ended) {
                    $mission['payload']['claude_ended_at'] = time();
                }
                $this->store->save($mission); return $this->schedule($run);
            }
            if (time() < ($mission['payload']['claude_outputs_after'] ?? 0)) {
                return $this->schedule($run);
            }
            $ends = !$stop && ($session['stop_reason']['type'] ?? '') === 'end_turn';
            if ($ends && $this->sentBack($mission, self::lastSaid($events)['text'] ?? '', $current)) {
                return $this->waiting($this->store->get($mission['id']), $run, 'running');
            }
            if ($ends) {
                $this->keepAnswer($mission, $events);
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
            // Read again last: whoever wrote while the work was ending is heard, not turned away. One who writes after
            // this line finds it over, or changes it first and finish() starts again.
            $mission = $this->store->get($mission['id']);
            if (!$stop && !$refused && ($session['status'] ?? '') === 'idle' && $this->unread($mission) !== []) {
                return $this->waiting($mission, $run, 'running');
            }
            $mission = MissionErrorLimit::clear($mission);

            return $this->finish($mission, $run, $stop ? 'cancelled' : ($failed ? 'failed' : 'succeeded'), $cost);
        } catch (\Throwable $error) {
            if ($error instanceof MissionException && $error->reason === 'mission_lease_lost') { return false; }
            if ($error instanceof MissionException && isset($run, $mission) && $this->again($error->reason, $mission)) {
                return $this->schedule($run);
            }
            if (isset($mission)) {
                $mission = $this->store->get($mission['id']);
                $reason = MissionErrorLimit::reason($error);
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

    /** Gives the work its session: the one its conversation left, or a new one. Null when this pass stops there. */
    private function open(array $mission, array $run, WorkspaceEntity $workspace): ?array
    {
        $this->runtime->admit($mission['workspace_id']);
        if ($this->continuation?->isNear($mission) || !$this->slot($mission)) {
            return null;
        }
        $this->billing->maintain($workspace, $mission);
        if (!empty($mission['payload']['session_creation_started'])) {
            return $this->opened($mission, $this->lostSession($mission));
        }
        // Moins d'un centime de plafond : la session ne peut pas s'ouvrir. Le travail attend un budget, comme
        // à son plafond, au lieu de repasser sans fin par « en vérification » (recette t07, 30/09).
        $mission = $this->extendBudget($workspace, $mission, 0);
        if (Profile::ceiling($mission) < 1) {
            $this->waiting($mission, $run, 'waiting_budget');

            return null;
        }

        return $this->continuation?->adopt($mission) ?? $this->create($mission);
    }

    /**
     * Opens a session. Its first message leaves like the others, a moment later: the engine only streams what it says
     * to whoever already listens, and the page saw a short answer in one piece at its end (essai 25/12).
     */
    private function create(array $mission): ?array
    {
        $body = $this->configuration->build($mission);
        $mission['payload']['session_signature'] = $this->configuration->signature($mission);
        $mission['payload']['session_creation_started'] = true;
        $mission['payload']['attempt_started_at'] = time();
        $mission = $this->store->save($mission);
        try {
            return $this->opened($mission, $this->client->request('POST', '/sessions', $body));
        } catch (\Throwable $e) {
            if (ManagedAgentsClient::rejected($e)) {
                $mission['payload']['session_creation_started'] = false;
            }
            // An empty Claude account stops the work at once and says so, instead of 30 min
            // « en vérification » (28/09). The admins were told by the client.
            $empty = $e instanceof MissionException && $e->reason === 'usage_limit_exceeded';
            if ($empty) {
                $mission['payload']['context_revoked'] = true;
                $mission['payload']['error'] = 'usage_limit_exceeded';
            }
            $this->store->save($mission);

            return $empty ? null : throw $e;
        }
    }

    /** The session whose creation was never confirmed, found by the marks it carries. */
    private function lostSession(array $mission): array
    {
        $matches = [];
        foreach ($this->client->pages('/sessions') as $candidate) {
            $marks = $candidate['metadata'] ?? [];
            if (
                ($marks['avatawork_mission'] ?? '') === $mission['id']
                && ($marks['avatawork_attempt'] ?? '') === $mission['payload']['attempt_id']
            ) {
                $matches[] = $candidate;
            }
        }
        if (count($matches) !== 1) {
            throw new MissionException('session_creation_requires_reconciliation');
        }

        return $matches[0];
    }

    private function opened(array $mission, array $session): array
    {
        $mission['payload']['session_id'] = ManagedAgentsClient::id($session['id']);
        $mission['status'] = 'running';

        return $this->store->save($mission, 'mission.session_created');
    }

    /**
     * Sends the session a message of the person, with what goes with it, or one the application wrote, as it is. The
     * first of a work that goes on in a session opens its turn as a new session would.
     */
    private function say(array $mission, array $command, array $session): array
    {
        $payload = $command['payload'];
        // « Do it differently »: what the Agent is doing stops there, and the message is read at once.
        $cuts = !empty($payload['input']['interrupt']) && ($session['status'] ?? '') === 'running';
        // A work's first message says what it rests on, whoever wrote it.
        $spoken = isset($payload['actor_id']) || !empty($payload['opens'])
            || !isset($mission['payload']['initial_command_id']);
        if ($spoken && !isset($payload['context'])) {
            if (!empty($payload['sources'])) {
                $this->configuration->mount($mission);
            }
            $told = $mission;
            $told['payload']['interrupted'] = $cuts || !empty($mission['payload']['interrupted']);
            // Read once and kept: sent again after a cut, the message must be the same word for word.
            $command['payload']['context'] = $this->configuration
                ->context($told, $mission['payload']['session_told'] ?? []);
            $command = $this->store->save($command);
        }
        $events = isset($mission['payload']['initial_command_id'])
            ? [$this->configuration->message($mission, $command)] : $this->configuration->opening($mission, $command);
        $said = null;
        foreach ($events as $i => $event) {
            $before = $cuts && $i === 0 ? [['type' => 'user.interrupt']] : [];
            $said = $this->outbox->send($mission, $event, $command['id'] . ($i === 0 ? '' : ':' . $i), $before);
        }
        $mission = $this->store->get($mission['id']);
        $mission['payload']['initial_command_id'] ??= $command['id'];
        $mission['payload']['said'] = ['id' => $said, 'at' => time()];
        if (isset($payload['last_turn'])) {
            $mission['payload']['last_turns'] = $payload['last_turn'];
            $mission['payload']['final_turn'] = true;
        }
        $command['payload']['event_id'] = $said;
        if ($spoken) {
            $mission['payload']['session_told'] = $command['payload']['context']['told'];
            $mission = (new MissionAttempts($this->store))->goOn($mission);
        }
        $mission = $this->store->save($mission);
        $command['status'] = 'done';
        $this->store->save($command);

        return $mission;
    }

    /**
     * The messages the session has not received, oldest first.
     *
     * @return list<array<string,mixed>>
     */
    private function unread(array $mission): array
    {
        $unread = [];
        foreach ($this->store->all('command', $mission['workspace_id'], $mission['id']) as $command) {
            if (
                $command['status'] !== 'pending' || ($command['payload']['type'] ?? '') !== 'message'
                || $command['id'] === ($mission['payload']['initial_command_id'] ?? null)
            ) {
                continue;
            }
            if (!$this->access->speaks($mission, $command['owner_id'])) {
                // Whoever wrote it lost their right to since.
                $command['status'] = 'rejected';
                $this->store->save($command);
                continue;
            }
            array_unshift($unread, $command);
        }

        return $unread;
    }

    /**
     * The last message sent, while the session may not have read it yet: two minutes from the end of the turn it waits
     * behind, however long that turn was.
     */
    private static function unheard(array $mission, array $events): ?string
    {
        $said = $mission['payload']['said'] ?? [];
        $stops = array_filter($events, static fn (array $event): bool =>
            ($event['type'] ?? '') === 'session.status_idle');
        $free = (int) strtotime((string) (end($stops)['processed_at'] ?? ''));

        return time() - max($said['at'] ?? 0, $free) < Outbox::RESEND_AFTER ? $said['id'] ?? null : null;
    }

    /**
     * The person holds the work: an Agent in the middle of a turn is interrupted, and nothing else starts.
     *
     * @return ?string the state the work waits in; null when the Agent had finished by itself
     */
    private function hold(array $mission, array $session, ?string $unheard): ?string
    {
        $interrupted = !empty($mission['payload']['pause']['interrupted']);
        $idle = in_array($session['status'] ?? '', ['idle', 'terminated'], true);
        if ($idle && $session['stop_reason'] === null && $unheard !== null) {
            // About to read the last message: interrupted at the next pass.
            return 'running';
        }
        if (!$idle) {
            // ponytail: read again just before, a turn that ends by itself is seen in all but the last instants; there
            // the Agent says it had finished. The order of the two events in the history would tell them apart.
            if (!$interrupted && $this->provider->stopped($mission['payload']['session_id'])) {
                return 'running';
            }
            $mission['payload']['pause']['interrupted'] = true;
            $mission = $interrupted ? $mission : $this->store->save($mission);
            $this->provider->interrupt($mission['payload']['session_id'], $mission['id'] . ':pause');

            return 'running';
        }
        $over = !$interrupted && in_array($session['stop_reason']['type'] ?? '', ['end_turn', 'refusal'], true)
            && $this->unread($mission) === [] && !$this->media?->waiting($mission);

        return $over || $session['status'] === 'terminated' ? null : MissionPause::STATUS;
    }

    /**
     * The person changed how far the Agent goes alone (MissionService::inMode). Portia's own actions obey at once:
     * each reads the mode as it is asked for. What the engine lets through by itself follows as soon as the Agent
     * stops for a moment, and its turn is cut short only to plan instead of doing, or to be asked again before its
     * connections write.
     *
     * @return ?array the work as it goes on; null while its turn has to end first
     */
    private function inItsMode(array $mission, array $session): ?array
    {
        $payload = $mission['payload'];
        $status = $session['status'] ?? '';
        $stop = $session['stop_reason']['type'] ?? '';
        if ($payload['session_mode'] !== $payload['authorization_mode'] && $status !== 'terminated') {
            $cuts = AuthorizationMode::cutsShort($payload);
            if (($cuts && $stop === 'requires_action') || (!$cuts && $status !== 'idle')) {
                // The answers these calls wait for go first; the turn they set going again is cut at the next pass.
                return $mission;
            }
            if ($status !== 'idle') {
                if (empty($payload['interrupted']) && $this->provider->stopped($payload['session_id'])) {
                    // It ended by itself meanwhile.
                    return null;
                }
                if ($this->unread($mission) === []) {
                    $this->store->create(
                        'command',
                        $mission['workspace_id'],
                        $mission['owner_id'],
                        $mission['id'] . ':mode:' . $mission['revision'],
                        ['type' => 'message', 'text' => MissionPause::RESUME, 'opens' => true],
                        $mission['id'],
                    );
                }
                $mission['payload']['interrupted'] = true;
                $this->store->save($mission);
                $this->provider->interrupt($payload['session_id'], $mission['id'] . ':mode');

                return null;
            }
            if ($cuts && $stop === '') {
                // About to read the last message.
                return null;
            }
            $this->configuration->allow($mission);
        }
        unset($mission['payload']['session_mode']);

        return $this->store->save($mission);
    }

    /** Something of its sandbox or of a connected tool that waits for a decision: its card, or the plan's refusal. */
    private function nativeRequest(array $mission, array $event): array
    {
        $plan = $this->breaksPlan($mission, $event);
        $name = $event['name'] ?? $this->text('Claude tool');
        $isConnected = ($event['type'] ?? '') === 'agent.mcp_tool_use';

        return $this->store->create(
            'operation',
            $mission['workspace_id'],
            $mission['owner_id'],
            'native:' . $mission['payload']['session_id'] . ':' . $event['id'],
            [
                'name' => $name,
                'arguments' => $event['input'] ?? [],
                'fingerprint' => MissionStore::fingerprint($event),
                'label' => $isConnected
                    ? self::serverLabel($mission, (string) ($event['mcp_server_name'] ?? '')) . ' · ' . $name : null,
                'refusal_reason' => $plan ? AuthorizationMode::PLAN_REFUSAL : null,
                'native_provider' => Provider::ANTHROPIC,
                'event_id' => $event['id'],
                'attempt_id' => $mission['payload']['attempt_id'],
                'result' => null,
            ],
            $mission['id'],
            $plan ? 'rejected' : 'waiting_approval',
        );
    }

    /** While planning, a connection's tool that changes something is refused at once: nobody has to do it by hand. */
    private function breaksPlan(array $mission, array $event): bool
    {
        return ($mission['payload']['authorization_mode'] ?? '') === AuthorizationMode::PLAN
            && ($event['type'] ?? '') === 'agent.mcp_tool_use'
            && $this->connections?->readsOnly($mission, $event['mcp_server_name'] ?? '', $event['name'] ?? '') !== true;
    }

    /**
     * Its history summed up by the engine, the session may have lost what came with the messages: the next one says it
     * all again. Not the conversation, which the summary holds.
     */
    private static function afterCompaction(array $payload, array $events): array
    {
        $summed = array_column(array_filter($events, static fn (array $event): bool =>
            ($event['type'] ?? '') === 'agent.thread_context_compacted' && empty($event['session_thread_id'])), 'id');
        $last = end($summed);
        if ($last !== false && $last !== ($payload['session_compacted'] ?? null)) {
            $payload['session_compacted'] = $last;
            $payload['session_told'] = array_intersect_key($payload['session_told'] ?? [], ['exchange' => true]);
        }

        return $payload;
    }

    /** How much the session holds now: what its next message reads again, whole, once the engine's cache is gone. */
    private static function weighed(array $payload, array $events): array
    {
        $requests = array_filter($events, static fn (array $event): bool =>
            ($event['type'] ?? '') === 'span.model_request_end' && empty($event['session_thread_id']));
        $usage = end($requests)['model_usage'] ?? null;
        if ($usage !== null) {
            $payload['context_tokens'] = array_sum(array_intersect_key($usage, array_flip(
                ['input_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens', 'output_tokens'],
            )));
        }

        return $payload;
    }

    /** A call left without an answer would refuse the conversation's next message: the turn is closed with the stop. */
    private function closeTurn(array $mission, array $session): void
    {
        $reason = $session['stop_reason'] ?? [];
        if (($reason['type'] ?? '') !== 'requires_action' || isset($mission['payload']['claude_outputs_after'])) {
            return;
        }
        $calls = implode(',', $reason['event_ids'] ?? []);
        try {
            $this->outbox->send($mission, ['type' => 'user.interrupt'], 'stop:' . $calls);
        } catch (MissionException $e) {
            // The stop itself never waits on this.
            if (!ManagedAgentsClient::rejected($e)) {
                throw $e;
            }
        }
    }

    /** The files of this work; those the session held before it are the works' before. */
    private function collect(array $mission, string $sid): void
    {
        if (($mission['payload']['authorization_mode'] ?? '') === AuthorizationMode::PLAN) {
            // What it wrote to prepare its plan is a draft: a plan hands nothing over.
            return;
        }
        foreach ($this->provider->files($sid) as $file) {
            if (
                !in_array($file['id'], $mission['payload']['session_base']['files'] ?? [], true)
                && !$this->artifacts->draft($mission, $file)
            ) {
                $this->artifacts->capture($mission, $file);
            }
        }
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

    /** What the Agent said last is its answer. */
    private function keepAnswer(array $mission, array $events): void
    {
        $said = self::lastSaid($events);
        if (($said['text'] ?? '') !== '') {
            $key = 'claude:' . $mission['payload']['session_id'] . ':' . $said['id'];
            $this->artifacts->text($mission, $key, $said['text']);
        }
    }

    /**
     * The Agent's last words in these events.
     *
     * @return array{id:string,text:string}|null
     */
    private static function lastSaid(array $events): ?array
    {
        foreach (array_reverse($events) as $event) {
            if (($event['type'] ?? '') === 'agent.message') {
                $said = array_filter(
                    $event['content'] ?? [],
                    static fn (array $part): bool => ($part['type'] ?? '') === 'text',
                );

                return ['id' => $event['id'], 'text' => implode("\n", array_column($said, 'text'))];
            }
        }

        return null;
    }

    /**
     * Its documents are read by someone who did not write them before they are its last word; what is wrong goes back
     * to it, once, while the budget still pays for a correction (25/12).
     * ponytail: the first 6,000 characters of six documents; read them whole if errors slip through further down.
     */
    private function sentBack(array $mission, string $answer, ?float $current): bool
    {
        $payload = $mission['payload'];
        $spent = $this->total($mission, $current);
        $affordable = !empty($payload['auto_budget']) || $spent <= 0.7 * (float) ($payload['credit_cap'] ?? 0);
        if (
            $this->reviewer === null || !empty($payload['proofread']) || !empty($payload['final_turn'])
            || $spent === null || !$affordable || $this->unread($mission) !== []
        ) {
            return false;
        }
        $documents = [];
        foreach ($this->store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
            $name = basename((string) ($artifact['payload']['path'] ?? ''));
            if ($artifact['status'] === 'done' && $name !== '' && ($artifact['payload']['excerpt'] ?? '') !== '') {
                // The latest first: a document corrected meanwhile is read as it is now.
                $documents += [$name => $artifact['payload']['excerpt']];
            }
        }
        foreach ($this->store->all('operation', $mission['workspace_id'], $mission['id']) as $operation) {
            $documents += self::writtenInPortia($operation);
        }
        if ($documents === []) {
            return false;
        }
        $review = $this->reviewer->proofread($mission, $answer, array_slice($documents, 0, 6, true));
        $mission = $this->store->get($mission['id']);
        $mission['payload']['proofread'] = true;
        $mission['payload']['review_credits'] = (float) ($payload['review_credits'] ?? 0) + $review['credits'];
        $mission = $this->store->save($mission, 'mission.proofread', ['errors' => $review['errors']]);
        if ($review['errors'] === []) {
            return false;
        }
        $this->store->create(
            'command',
            $mission['workspace_id'],
            $mission['owner_id'],
            $mission['id'] . ':proofread:' . $mission['payload']['attempt_id'],
            ['type' => 'message', 'text' => sprintf(self::PROOFREAD, implode("\n- ", $review['errors']))],
            $mission['id'],
        );

        return true;
    }

    /**
     * A text it wrote or corrected in Portia is a deliverable too, as it stood after that change (essai 25/12).
     *
     * @param array<string,mixed> $operation
     * @return array<string,string> its title and its first words
     */
    private static function writtenInPortia(array $operation): array
    {
        $path = (string) ($operation['payload']['arguments']['path'] ?? '');
        $isText = preg_match('#^/api/editor/documents(/[\w-]+)?/?$#', $path) === 1;
        if ($operation['status'] !== 'done' || !$isText || !empty($operation['payload']['read_only'])) {
            return [];
        }
        $answer = json_decode((string) ($operation['payload']['result']['output'] ?? ''), true)['answer'] ?? [];
        $text = trim((string) ($answer['content'] ?? ''));

        return $text === '' ? [] : [(string) ($answer['title'] ?? 'Document') => mb_substr($text, 0, 6000)];
    }

    /**
     * Its budget spent, the Agent hands over what it has instead of stopping empty (t07, 06/10: the Veille spent its
     * 300 credits on 9 searches in one turn and delivered nothing, four days out of four; 24/12: the same in the
     * chat). One turn more, asked to finish without searching; the person still pays at most the cap they signed.
     * ponytail: 20 ¢ at most, the turn reads the whole context; size it from the context if it falls short.
     */
    private function giveLastTurn(array $mission, array $session, int $consumed): void
    {
        $most = (string) ($consumed + Profile::lastTurn($mission));
        $this->client->request('POST', '/sessions/' . $mission['payload']['session_id'], [
            'budget' => ['type' => 'limit', 'max_list_cost' => ['amount' => $most, 'currency' => 'USD']],
        ]);
        // Once for each budget: more of it added later ends in a last turn of its own.
        $count = ($mission['payload']['last_turns'] ?? 0) + 1;
        $command = $this->store->create(
            'command',
            $mission['workspace_id'],
            $mission['owner_id'],
            $mission['id'] . ':last-turn:' . $count,
            ['type' => 'message', 'text' => self::LAST_TURN, 'last_turn' => $count, 'input' => ['interrupt' => true]],
            $mission['id'],
        );
        // The raised budget set the turn it was in going again: the message cuts in, or it would search on.
        $this->say($mission, $command, ['status' => 'running'] + $session);
    }

    /** More budget after its last turn: the session gets it, then the Agent is told to go on. */
    private function goOnAfterLastTurn(array $mission, array $unread): void
    {
        $path = '/sessions/' . $mission['payload']['session_id'];
        $this->client->request('POST', $path, ['budget' => Profile::budget($mission)]);
        // Whoever adds budget says so themselves (MissionService); credits that come back say nothing.
        if ($unread === []) {
            $this->store->create(
                'command',
                $mission['workspace_id'],
                $mission['owner_id'],
                $mission['id'] . ':goes-on:' . $mission['payload']['last_turns'],
                ['type' => 'message', 'opens' => true, 'text' => self::GOES_ON],
                $mission['id'],
            );
        }
        $mission = $this->store->get($mission['id']);
        unset($mission['payload']['final_turn']);
        $this->store->save($mission);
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
        try {
            $budget = Profile::budget($mission);
        } catch (MissionException $e) {
            if ($e->reason !== 'insufficient_credits') {
                throw $e;
            }
            $budget = Profile::limit($mission, 1);
        }
        if ((int) $budget['max_list_cost']['amount'] >= (int) $remote) { return; }
        // Un refus (session occupée) se rejoue au passage suivant ; le plafond Avatawork reste la limite facturée.
        try { $this->client->request('POST', '/sessions/' . $sid, ['budget' => $budget]); } catch (MissionException) {}
    }

    /**
     * An automatic budget follows the work past what its session reached (in cents), as long as the workspace's
     * balance covers it. Each growth has its own key: a pass cut in the middle finds it again, and what the balance
     * did not cover once is completed as soon as it does. Nothing is held for a step it could not pay.
     * Past a point it stops growing by itself: from there the person decides, as for a budget they signed.
     */
    private function extendBudget(WorkspaceEntity $workspace, array $mission, int $reached): array
    {
        $payload = $mission['payload'];
        if (empty($payload['auto_budget']) || Profile::ceiling($mission) > $reached) {
            return $mission;
        }
        if (MissionBilling::mustAsk($mission)) {
            $mission = $this->store->get($mission['id']);
            $mission['payload']['auto_budget'] = false;

            return $this->store->save($mission);
        }
        $key = $payload['attempt_id'] . ':' . MissionBilling::growthKey($mission);
        $row = $this->store->byKey('budget_extension', $mission['workspace_id'], $key);
        if (!$row) {
            // As many tranches as it lacks for one more turn, taken at 20 ¢: a burst of generations commits several
            // at once (30/09, 16 shots launched together).
            $slice = max(1.0, (float) ($payload['budget_slice'] ?? 1));
            $short = Profile::capFor($mission, $reached + 20) - (float) $payload['credit_cap'];
            $lacking = $slice * max(1, ceil($short / $slice));
            $amount = min($lacking, MissionBilling::available($workspace) ?? PHP_FLOAT_MAX);
            $grown = $mission;
            $grown['payload']['credit_cap'] = (float) $payload['credit_cap'] + $amount;
            if (Profile::ceiling($grown) <= $reached) {
                return $mission;
            }
            $row = $this->store->create(
                'budget_extension',
                $mission['workspace_id'],
                $mission['owner_id'],
                $key,
                ['amount' => $amount],
                $mission['id'],
            );
        }
        $amount = (float) $row['payload']['amount'];
        if (empty($row['payload']['reservation_id'])) {
            try {
                $row['payload']['reservation_id'] = $this->billing->reserve($workspace, $mission, $key, $amount);
            } catch (InsufficientCreditsException) {
                // Spent elsewhere in the meantime: the next pass counts again.
                $this->store->delete($row['id']);

                return $mission;
            }
            $row = $this->store->save($row);
        }
        $mission = $this->store->get($mission['id']);

        return $this->store->save(MissionBilling::grow($mission, $row['payload']['reservation_id'], $amount));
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
    /** @param array<string,array<string,mixed>> $events */
    private static function usedSandbox(array $events): bool
    {
        foreach ($events as $event) {
            $tool = ($event['type'] ?? '') === 'agent.tool_use' ? $event['name'] ?? '' : '';
            if (in_array($tool, ['bash', 'write', 'edit'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lists what the session did. What the person wrote meanwhile takes its place where the Agent read it; and its
     * last words before each message or « Resume », like those that end its turn, are its side of the conversation,
     * not a step.
     *
     * @return array<string,array<string,mixed>> the events, by their id
     */
    private function follow(array $mission, array $events, bool $isOver): array
    {
        $written = [];
        foreach ($this->store->all('command', $mission['workspace_id'], $mission['id']) as $command) {
            $payload = $command['payload'];
            if (isset($payload['event_id']) && (isset($payload['actor_id']) || !empty($payload['opens']))) {
                $written[$payload['event_id']] = $command;
            }
        }
        $answers = [];
        $said = null;
        foreach ($events as $event) {
            if (isset($written[$event['id']])) {
                $answers[] = $said;
                $said = null;
            } elseif (($event['type'] ?? '') === 'agent.message') {
                $said = $event['id'];
            }
        }
        if ($isOver) {
            $answers[] = $said;
        }
        $indexed = [];
        $latest = '';
        foreach (self::withResults($events) as $event) {
            $indexed[$event['id']] = $event;
            $command = $written[$event['id']] ?? null;
            if ($command !== null && !isset($command['payload']['follows'])) {
                $command['payload']['follows'] = $latest;
                $this->store->save($command);
            }
            $event['avatawork_final'] = in_array($event['id'], $answers, true);
            $latest = $this->capture($mission, $event) ?? $latest;
        }

        return $indexed;
    }

    /** What the person reads: never the engine's own names, « avatawork-… » or « anthropic.advisor ». */
    private static function helperName(array $agent, array $labels): string
    {
        $name = (string) ($agent['name'] ?? '');

        return match (true) {
            isset($labels[$name]) => $labels[$name],
            ($agent['type'] ?? '') === 'advisor' => 'Conseiller',
            $name === '', str_starts_with($name, 'avatawork-') => 'Collaborateur',
            default => $name,
        };
    }

    /** Each call with what it answered, once it has: the thread then tells it is over, and how. */
    private static function withResults(array $events): array
    {
        $results = [];
        foreach ($events as $event) {
            if (str_ends_with($event['type'] ?? '', 'tool_result')) {
                $call = $event['custom_tool_use_id'] ?? $event['mcp_tool_use_id'] ?? $event['tool_use_id'] ?? '';
                $results[$call] = $event;
            }
        }

        return array_map(
            static fn (array $event): array => $event + ['avatawork_result' => $results[$event['id']] ?? null],
            $events,
        );
    }

    /** What a call answered, in words. */
    private static function answered(?array $result): string
    {
        $content = $result['content'] ?? '';
        $words = is_array($content) ? array_filter(array_column($content, 'text'), 'is_string') : [$content];

        return trim(implode("\n", $words));
    }

    /** How a call ended, or that it runs. Ours say it in their own words. */
    private static function outcome(?array $result): string
    {
        if ($result === null) {
            return 'running';
        }
        if (($result['is_error'] ?? false) !== true) {
            return 'done';
        }
        $own = $result['type'] === 'user.custom_tool_result' ? json_decode(self::answered($result), true) : null;

        return $own['status'] ?? 'failed';
    }

    /** @return ?string the line it makes in the thread */
    private function capture(array $mission, array $event): ?string
    {
        $type = $event['type'] ?? '';
        $status = 'pending';
        $item = ['id' => $event['id'], 'status' => 'completed', 'subagent_id' => $event['session_thread_id'] ?? null];
        if ($type === 'agent.message') {
            $item += ['type' => 'message', 'role' => 'assistant', 'phase' => !empty($event['avatawork_final']) ? 'final_answer' : 'commentary', 'content' => array_map(fn ($c) => ($c['type'] ?? '') === 'text' ? ['type' => 'output_text', 'text' => $c['text']] : ['type' => 'redacted'], $event['content'] ?? [])];
        } elseif (in_array($type, ['agent.tool_use', 'agent.mcp_tool_use', 'agent.custom_tool_use'], true)) {
            $status = self::outcome($event['avatawork_result'] ?? null);
            $item['status'] = $status === 'failed' ? $status : $item['status'];
            if ($type === 'agent.mcp_tool_use' && isset($event['avatawork_result'])) {
                // Cut before it is stored.
                $text = self::answered($event['avatawork_result']);
                $item += ['output' => mb_substr($text, 0, 8000), 'output_length' => mb_strlen($text)];
            }
            $item += ['type' => 'mcp_call', 'name' => $event['name'] ?? '', 'server_label' => self::serverLabel($mission, (string) ($event['mcp_server_name'] ?? '')), 'output' => '',
                    'label' => $type === 'agent.custom_tool_use' ? self::toolLabel(
                        $mission,
                        (string) ($event['name'] ?? ''),
                        is_array($event['input'] ?? null) ? $event['input'] : [],
                        self::answered($event['avatawork_result'] ?? []),
                    ) : null]
                + ($type === 'agent.mcp_tool_use' ? ['arguments' => $event['input'] ?? []] : [])
                // Un outil natif (bash, write, web_fetch…) : ce qui le dit en une phrase, pas le contenu d'un fichier écrit (25/09).
                + ($type === 'agent.tool_use' ? ['native' => true, 'arguments' => array_map(fn ($v) => mb_substr((string) $v, 0, 2000),
                    array_filter(array_intersect_key(is_array($event['input'] ?? null) ? $event['input'] : [], array_flip(['command', 'file_path', 'path', 'url', 'query', 'pattern'])), 'is_scalar'))] : []);
        } elseif (str_starts_with($type, 'span.outcome_evaluation_')) {
            $item += ['type' => 'message', 'phase' => 'commentary', 'content' => [['type' => 'output_text', 'text' => $this->text('Evaluation: :result', null, [':result' => is_string($event['result'] ?? null) ? $event['result'] : $type])]]];
        } else {
            return null;
        }
        $row = $this->store->create(
            'item',
            $mission['workspace_id'],
            $mission['owner_id'],
            Provider::ANTHROPIC . ':' . $mission['payload']['attempt_id'] . ':' . $event['id'],
            ['item' => $item],
            $mission['id'],
            $status,
        );
        if ($row['payload']['item'] !== $item || $row['status'] !== $status) {
            $row['payload']['item'] = $item;
            $row['status'] = $status;
            $this->store->save($row);
        }

        return $row['id'];
    }
    /** An Avatawork action reads by its label (« Voir les modèles d'image et de vidéo »), not « Claude · list_media_models » (recette 26/09). */
    public static function toolLabel(array $mission, string $name, array $arguments = [], string $answer = ''): ?string
    {
        if ($name === MissionTools::OPEN) {
            $title = json_decode($answer, true)['title'] ?? '';
            return $title === '' ? MissionTools::OPEN_LABEL : 'Ouvrir « ' . mb_substr($title, 0, 80) . ' »';
        }
        if (in_array($name, [MissionTools::REMEMBER, MissionTools::REMEMBER_TEAM], true)) {
            $text = trim((string) ($arguments['text'] ?? ''));
            return $text === '' ? 'Oublier ce qui était retenu' : 'Retenir : « ' . mb_substr($text, 0, 120) . ' »';
        }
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
        // Portia's own actions are not in the profile: one list names them everywhere (25/12: a card read
        // « remember for team »).
        $own = MissionTools::label($name);
        if ($own !== null) {
            return $own;
        }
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
    /** Nothing went wrong: the next pass takes up what this one could not finish. */
    private function again(string $reason, array $mission): bool
    {
        return match ($reason) {
            // A send not yet seen in the session's history: looked for again, then sent again (Outbox, t19).
            'provider_command_unconfirmed',
            // Someone acted on the work during this pass: the next one starts from what they did.
            'concurrent_update_retry' => true,
            'mission_not_executing' => !empty($this->store->get($mission['id'])['payload']['cancel_requested']),
            default => false,
        };
    }

    private function schedule(array $run): bool
    {
        $run['next_at'] = time() + (int) $this->runtime->get('poll_seconds', 5);
        try {
            $this->store->save($run);
        } catch (MissionException $e) {
            // Someone acted on the work during this pass: it is due already.
            if ($e->reason !== 'concurrent_update_retry') {
                throw $e;
            }
        }

        return false;
    }

    /**
     * The files of the Library the Agent just asked to open are in its terminal before it hears so.
     *
     * @param array<string,string> $opened the items, by the key of their answer
     * @param array<string,array<string,mixed>> $answers
     * @return array<string,array<string,mixed>>
     */
    private function bring(array $mission, array $opened, array $answers): array
    {
        foreach ($opened as $key => $item) {
            $one = $mission;
            $one['payload']['sources'] = [['type' => 'library_item', 'id' => $item]];
            try {
                $this->configuration->mount($one);
            } catch (MissionException $refused) {
                $final = ['anthropic_http_400', 'anthropic_http_413', 'input_requires_extraction_or_batches'];
                if (!in_array($refused->reason, $final, true)) {
                    throw $refused;
                }
                $answers[$key]['is_error'] = true;
                $answers[$key]['content'] = [['type' => 'text', 'text' => 'Ce fichier n’a pas pu être ouvert : il est '
                    . 'trop lourd ou d’un type refusé. Dis-le, sans supposer ce qu’il contient.']];
            }
        }

        return $answers;
    }

    /** What holds the work: an answer of the person's, their approval, an action still under way, or nothing. */
    private function awaited(array $mission): ?string
    {
        $operations = $this->store->all('operation', $mission['workspace_id'], $mission['id']);
        $states = array_column(iterator_to_array($operations, false), 'status');

        return match (true) {
            in_array('waiting_answer', $states, true) => 'waiting_user',
            in_array('waiting_approval', $states, true) => 'waiting_approval',
            array_diff($states, ['done', 'failed', 'rejected', 'reconciliation']) !== [] => 'running',
            default => null,
        };
    }

    private function waiting(array $mission, array $run, string $state): bool
    {
        $mission = MissionErrorLimit::clear($this->store->get($mission['id']));
        $mission['status'] = $state;
        $mission['payload']['execution_status'] = $state;
        // It goes on: what was noted of the end of an earlier turn no longer holds.
        unset($mission['payload']['claude_outputs_after'], $mission['payload']['claude_ended_at']);
        // Une attente de quelqu'un rend la place : le 25/09, un travail « en attente de
        // budget » depuis 7 h bloquait tout autre travail. Elle se reprend avant la relance.
        $someone = ['waiting_approval', 'waiting_user', 'waiting_budget', MissionPause::STATUS];
        if (in_array($state, $someone, true)) {
            $mission['payload']['waiting_since'] ??= time();
        } elseif (isset($mission['payload']['waiting_since'])) {
            $waited = time() - $mission['payload']['waiting_since'];
            $mission['payload']['waited_seconds'] = ($mission['payload']['waited_seconds'] ?? 0) + $waited;
            unset($mission['payload']['waiting_since']);
        }
        $this->store->save($mission, 'mission.updated');
        if (isset($mission['payload']['waiting_since'])) {
            $this->store->releaseSessionSlot($mission);
        }
        return $this->schedule($run);
    }
    private function finish(array $mission, array $run, string $status, float $cost): bool
    {
        [$workspace] = $this->access->identities($mission, false);
        $mission = $this->store->transaction(function () use ($mission, $workspace, $status, $cost): array {
            // The end first: someone who acted meanwhile keeps the work open, and it must not be paid yet.
            $mission['status'] = $status;
            unset($mission['payload']['pause']);
            $mission = $this->store->save($mission);
            $charged = $this->billing->settle($workspace, $mission, $cost);
            $mission['payload'] = [
                'charged_credits' => $charged,
                'observed_credits' => $cost,
                'execution_status' => $status,
                'financial_status' => 'settled',
                'finished_at' => time(),
                'absorbed_credits' => max(0, $cost - $charged),
            ] + $mission['payload'];
            $transient = ['usage_pending', 'provider_or_worker_unavailable'];
            if (in_array($mission['payload']['error'] ?? '', $transient, true)) {
                unset($mission['payload']['error']);
            }

            return $this->store->save($mission, 'mission.finished', ['status' => $status]);
        });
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
