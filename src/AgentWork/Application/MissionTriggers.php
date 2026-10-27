<?php
declare(strict_types=1);
namespace AgentWork\Application;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
final class MissionTriggers
{
    /** Ce qui précède, dans la consigne d'une exécution, le texte reçu par l'API ; la conversation l'affiche. */
    public const API_TEXT = "\n\nPrécision reçue avec cet appel :\n";
    public const API_TEXT_EN = "\n\nDetails received with this call:\n";

    public function __construct(private MissionStore $store, private MissionService $missions, private MissionAccess $access,
        private ?\AgentWork\Infrastructure\Chat\AutomationThread $thread = null, private ?RoutineAlerts $alerts = null,
        private ?AgentConnectors $connectors = null,
        private ?RoutineEvents $events = null) {}

    /**
     * A routine whose connector is unplugged waits for it (t07, 06/10): the run is skipped, not paid for, and the
     * person is told once, until it comes back. Unplugged Gmail used to cost a « not done » run every morning.
     * Marks or clears `connector_missing_since` on the trigger; the caller saves it.
     */
    private function waitsForConnector(array &$trigger, WorkspaceEntity $workspace, UserEntity $user): bool
    {
        $missing = $this->connectors?->missing($workspace, $user, $trigger['payload']['mission']['connectors'] ?? []) ?? [];
        if ($missing === []) {
            unset($trigger['payload']['connector_missing_since']);
            return false;
        }
        $trigger['payload']['connector_missing_since'] ??= time();
        $this->alerts?->stopped($trigger, 'connector_missing', (string) $trigger['payload']['connector_missing_since'], implode(', ', $missing));

        return true;
    }

    /**
     * Ce qu'un automatisme demande, en plus de la définition autorisée.
     *
     * Une mission lancée ainsi n'a pas de conversation et personne ne la
     * regarde : l'e-mail est le seul moyen d'apprendre qu'elle attend une
     * autorisation, qu'il lui manque du budget, ou qu'elle a fini. Le drapeau
     * existait de bout en bout ; aucun appelant ne le posait jamais.
     */
    private static function launched(array $trigger): array
    {
        // Un automatisme part toujours d'un Agent de /admin/agents. Ceux d'avant
        // s'arrêtent ici, et la page dit pourquoi.
        if (!is_string($trigger['payload']['mission']['agent_id'] ?? null)) { throw new MissionException('automation_agent_required', 409); }
        // `accept_credit_cap` n'y est plus : sans plafond dans la définition,
        // la tranche est calculée par le système et s'étend sur la réserve.
        // Une définition qui porte encore un plafond reste acceptée telle quelle.
        return $trigger['payload']['mission']
            + (isset($trigger['payload']['mission']['credit_cap']) ? ['accept_credit_cap' => true] : [])
            // La fin d'une exécution se dit par l'avis de la routine (résumé d'une ligne),
            // pas par l'e-mail générique d'une demande : voir notifyFinishedRuns().
            + ['notify_email' => false, 'authorization_mode' => \AgentWork\Domain\AuthorizationMode::UNATTENDED_DEFAULT];
    }

    /** Les plafonds de routines du forfait de l'espace ; sans forfait, aucun. */
    public static function planLimits(WorkspaceEntity $workspace): ?\Billing\Domain\ValueObjects\PlanConfig\RoutineConfig
    {
        return $workspace->getSubscription()?->getPlan()->getConfig()->routines;
    }

    private function skip(array $delivery, string $reason): void
    {
        $delivery['status'] = 'skipped';
        $delivery['payload']['error'] = $reason;
        $this->store->save($delivery);
    }

    /** Whether the routine's owner may read what an event is about (27/10). */
    private function readable(array $source, WorkspaceEntity $workspace, UserEntity $user): bool
    {
        try {
            $this->access->sources([$source], $workspace, $user);
        } catch (MissionException) {
            return false;
        }

        return true;
    }

    /** Les exécutions de routine lancées dans l'espace ces dernières 24 heures sont-elles sous le plafond du forfait ? */
    private function underDailyLimit(WorkspaceEntity $workspace, string $workspaceId): bool
    {
        $limits = self::planLimits($workspace);
        if ($limits === null) { return true; }
        $since = time() - 86400; $count = 0;
        foreach ($this->store->all('mission', $workspaceId) as $mission) {
            if ($mission['created_at'] < $since) { break; }
            if (!in_array($mission['payload']['created_by_trigger'] ?? 'manual', ['manual', 'chat'], true) && ++$count >= $limits->maxRunsPerDay) { return false; }
        }
        return $count < $limits->maxRunsPerDay;
    }

    /**
     * Ce que chaque exécution sans témoin demande à l'Agent : une ligne « Résumé : »,
     * comme le résumé d'une ligne des Routines de Claude, qui dit aussi quand le
     * travail n'a pas pu être fait. Une fin normale ne le disait pas : un Agent sans
     * accès à Gmail finissait « Terminé » (24/09).
     */
    public const SUMMARY_REQUEST = "\n\nTermine ta réponse finale par une seule ligne qui commence par « Résumé : » et dit en moins de vingt mots ce que cette exécution a trouvé ou produit."
        . " Si tu n'as pas pu faire ce qui était demandé (accès, outil ou source manquants, consigne impossible), commence cette ligne par « Résumé : Non fait — » suivi de la raison.";

    /** The same requests for an owner who doesn't read French (r07): their Agent answers in their language. */
    public const SUMMARY_REQUEST_EN = "\n\nEnd your final answer with one single line that starts with “Summary:” and says in fewer than twenty words what this run found or produced."
        . " If you couldn't do what was asked (missing access, tool or source, impossible instruction), start that line with “Summary: Not done —” followed by the reason.";

    /** Une routine qui surveille une condition peut se taire quand il n'y a rien. */
    private static function summaryRequest(array $trigger, bool $english = false): string
    {
        $quiet = ($trigger['payload']['notify_only_when'] ?? false) === true;
        if ($english) {
            return self::SUMMARY_REQUEST_EN . ($quiet ? ' If the instruction monitors something and there is nothing new to report, write exactly “Summary: nothing to report”.' : '');
        }
        return self::SUMMARY_REQUEST
            . ($quiet
                ? " Si la consigne surveille quelque chose et qu'il n'y a rien de nouveau à signaler, écris exactement « Résumé : rien à signaler »."
                : '');
    }

    /** Whether the routine's owner reads the interface in another language than French (r07). */
    private function ownerReadsEnglish(array $trigger): bool
    {
        try { [, $user] = $this->access->identities($trigger); }
        catch (\Throwable) { return false; }
        return !str_starts_with((string) $user->getLanguage()->value, 'fr');
    }

    /** La ligne « Résumé : » de la réponse de l'Agent, ou une chaîne vide. */
    public static function summaryOf(MissionStore $store, array $mission): string
    {
        foreach ($store->all('item', $mission['workspace_id'], $mission['id']) as $row) {
            $item = $row['payload']['item'] ?? [];
            if (($item['role'] ?? '') !== 'assistant' || ($item['phase'] ?? null) === 'commentary') { continue; }
            $text = '';
            foreach ($item['content'] ?? [] as $part) { if (($part['type'] ?? '') === 'output_text') { $text .= $part['text'] . "\n"; } }
            if (preg_match_all('/^[\s>*_#-]*(?:R[ée]sum[ée]|Summary)\s*[*_]*\s*:\s*(.+)$/miu', $text, $matches)) {
                return mb_substr(trim(str_replace(['**', '__'], '', end($matches[1]))), 0, 200);
            }
        }
        return '';
    }
    /**
     * Chaque exécution relit ce que la précédente a déposé.
     *
     * « Mets à jour cette note chaque lundi » : la définition garde les documents
     * du jour de l'accord ; sans ceci, chaque semaine repartait de la première version.
     * La définition acceptée ne change pas : seuls ses propres livrables s'y ajoutent.
     */
    private function withLastRun(array $trigger, array $input, bool $english = false): array
    {
        // ponytail: parcourt les demandes de l'espace, des plus récentes aux plus anciennes ;
        // un index demande→automatisme si un espace en accumule des milliers.
        foreach ($this->store->all('mission', $trigger['workspace_id']) as $previous) {
            if (($previous['payload']['created_by_trigger'] ?? null) !== $trigger['id'] || $previous['status'] !== 'succeeded') { continue; }
            $latest = [];
            foreach ($this->store->all('artifact', $previous['workspace_id'], $previous['id']) as $artifact) {
                if ($artifact['status'] === 'done' && isset($artifact['payload']['path'], $artifact['payload']['document_id'])) {
                    $latest[] = ['type' => 'library_item', 'id' => (string) $artifact['payload']['document_id']];
                }
            }
            if ($latest === []) { return $input; }
            $rest = array_values(array_filter($input['sources'] ?? [], fn ($s) => !in_array($s, $latest, true)));
            $input['sources'] = array_slice([...$latest, ...$rest], 0, 10);
            $input['prompt'] = ($input['prompt'] ?? '') . ($english
                ? "\n\nThe first attached documents are the ones the previous run delivered: they are the latest version, start from them."
                : "\n\nLes premiers documents joints sont ceux déposés par l'exécution précédente : c'est la version la plus récente, pars d'elle.");
            return $input;
        }
        return $input;
    }
    /**
     * Le budget signé est un plafond que le système peut baisser, jamais monter
     * (décisions du 23 et du 24/09) : 1,5 fois le plus haut coût réel des cinq
     * dernières exécutions réussies (le dernier coût seul arrêtait au plafond un briefing à 88 puis
     * 135), et le solde du jour. Une exécution arrêtée à son plafond rend à la
     * suivante le budget signé, pour ne pas s'enfermer dans un montant trop bas.
     */
    private function budgeted(array $trigger, array $input, WorkspaceEntity $workspace): array
    {
        if (!isset($input['credit_cap'])) { return $input; }
        $cap = (float) $input['credit_cap'];
        $finished = 0; $highest = 0.0;
        foreach ($this->store->all('mission', $trigger['workspace_id']) as $previous) {
            if (($previous['payload']['created_by_trigger'] ?? null) !== $trigger['id']) { continue; }
            if ($finished === 0 && !empty($previous['payload']['budget_ended'])) { break; }
            if (!in_array($previous['status'], ['succeeded', 'failed', 'cancelled'], true)) { continue; }
            if ($previous['status'] === 'succeeded') { $highest = max($highest, (float) ($previous['payload']['charged_credits'] ?? 0)); }
            if (++$finished === 5) { break; }
        }
        if ($highest > 0) { $cap = min($cap, max(1.0, ceil(1.5 * $highest))); }
        $available = MissionBilling::available($workspace);
        if ($available !== null && $available >= 0.0001) { $cap = min($cap, $available); }
        $input['credit_cap'] = $cap;
        return $input;
    }

    /** Une routine écoute un événement de dossier : l'ancien déclencheur « event », ou un déclencheur ajouté à une routine. */
    public static function listensTo(array $trigger, string $type): bool
    {
        return (($trigger['payload']['type'] ?? '') === 'event' && ($trigger['payload']['event_type'] ?? '') === $type)
            || in_array($type, $trigger['payload']['events'] ?? [], true);
    }

    /** Le dossier que la routine surveille : celui de l'ancien déclencheur, sinon celui de sa consigne. */
    public static function folderOf(array $trigger): string
    {
        if (!empty($trigger['payload']['folder_id'])) { return (string) $trigger['payload']['folder_id']; }
        foreach ($trigger['payload']['mission']['sources'] ?? [] as $source) {
            if (($source['type'] ?? '') === 'work_folder') { return (string) $source['id']; }
        }
        return '';
    }

    private function routineEvents(): RoutineEvents
    {
        return $this->events ?? new RoutineEvents();
    }

    /**
     * The run an event starts: what started it first among its sources, and a line saying so (trou n°12).
     * An event reaches the routines of its folder and of every folder above it (RoutineEvents::reaches).
     */
    private function eventMission(
        array $trigger,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $event,
        string $key,
    ): array {
        $input = $this->routineEvents()->intoRun($this->runInput($trigger, $workspace), $event, $user);

        return $this->missions->create($workspace, $user, $input, $key, $trigger['id']);
    }

    /**
     * « Appeler via l'API » : une exécution de plus, lancée par un programme qui
     * présente le jeton de la routine, avec un texte propre à cet appel.
     */
    public function fire(string $id, string $token, string $text, string $key): array
    {
        try { $trigger = $this->store->get($id); }
        catch (MissionException) { throw new MissionException('routine_not_found', 404); }
        $hash = $trigger['payload']['api']['token_hash'] ?? null;
        if ($trigger['kind'] !== 'trigger' || !is_string($hash) || $token === '' || !hash_equals($hash, hash('sha256', $token))) {
            throw new MissionException('routine_not_found', 404);
        }
        if ($trigger['status'] !== 'active') { throw new MissionException('routine_not_active', 409); }
        // ponytail: une exécution par minute et par routine ; un vrai quota par forfait si des appels légitimes s'en plaignent.
        if (time() - (int) ($trigger['payload']['api']['last_fired_at'] ?? 0) < 60) { throw new MissionException('routine_rate_limited', 429); }
        if (mb_strlen($text) > 4000) { throw new MissionException('routine_text_too_long', 422); }

        [$workspace, $user] = $this->access->identities($trigger);
        if (!$this->underDailyLimit($workspace, $trigger['workspace_id'])) { throw new MissionException('routine_daily_limit', 429); }
        $launchKey = 'api:' . $trigger['id'] . ':' . ($key !== '' ? $key : (string) time());
        $mission = (new MissionMandates($this->store))->admit($trigger['payload']['mandate_id'], $trigger['workspace_id'], $trigger['owner_id'], $trigger['payload']['mission'], $launchKey,
            function () use ($trigger, $workspace, $user, $text, $launchKey) {
                $input = $this->runInput($trigger, $workspace);
                if (trim($text) !== '') { $input['prompt'] .= ($this->ownerReadsEnglish($trigger) ? self::API_TEXT_EN : self::API_TEXT) . trim($text); }
                return $this->missions->create($workspace, $user, $input, $launchKey, $trigger['id']);
            });
        $trigger = $this->store->get($trigger['id']);
        $trigger['payload']['api']['last_fired_at'] = time();
        $this->store->save($trigger);

        return $this->started($trigger, $mission, $workspace, $user, $launchKey);
    }

    /** Ce qui part à chaque exécution : la définition acceptée, le dernier livrable, un budget réaliste. */
    private function runInput(array $trigger, WorkspaceEntity $workspace): array
    {
        $english = $this->ownerReadsEnglish($trigger);
        $input = $this->budgeted($trigger, $this->withLastRun($trigger, self::launched($trigger), $english), $workspace);
        $input['prompt'] = ($input['prompt'] ?? '') . self::summaryRequest($trigger, $english);
        // t07 (06/10): nine searches at once spent the Veille's whole budget before a line was written. Claude's agents
        // have no cap on web searches; the instruction carries one, sized to the run's budget.
        // ponytail: about one search per 100 credits (≈ 40 each with their reading, 05/10); measure if runs still stop empty.
        $searches = max(2, min(8, intdiv((int) ($input['credit_cap'] ?? 0), 100)));
        $input['prompt'] .= sprintf($english
            ? ' Your budget for this run is %d credits: do at most %d web searches, one at a time, then write your answer.'
            : ' Ton budget pour cette exécution est de %d crédits : fais au plus %d recherches web, une à la fois, puis rédige ta réponse.',
            (int) ($input['credit_cap'] ?? 0), $searches);
        return $input;
    }

    /**
     * Chaque exécution a sa conversation, comme une session de Claude. Elle
     * s'ouvre une fois le travail accepté : un départ refusé ne laisse pas de
     * conversation vide.
     */
    private function started(array $trigger, array $mission, WorkspaceEntity $workspace, UserEntity $user, string $key): array
    {
        try {
            if ($this->thread) {
                $conversation = $this->thread->open($trigger, $workspace, $user, $key);
                if (($mission['payload']['conversation_id'] ?? null) !== $conversation) {
                    $mission = $this->store->get($mission['id']);
                    $mission['payload']['conversation_id'] = $conversation;
                    $mission = $this->store->save($mission);
                }
            }
        } catch (\Throwable $error) { error_log('routine conversation: ' . $error->getMessage()); }
        $this->announce($trigger, $mission);
        return $mission;
    }

    /**
     * L'historique d'une routine, du plus récent au plus ancien, avec ce qui
     * s'est vraiment passé : livré, répondu sans fichier, arrêté au plafond,
     * échoué. Une pastille « terminé » ne suffit pas à savoir si le travail est fait.
     */
    public function runs(array $trigger, int $limit = 20): array
    {
        $runs = [];
        foreach ($this->store->all('mission', $trigger['workspace_id']) as $mission) {
            if (($mission['payload']['created_by_trigger'] ?? null) !== $trigger['id']) { continue; }
            $p = $mission['payload'];
            $runs[] = ['id' => $mission['id'], ...self::result($this->store, $mission), 'status' => $p['execution_status'] ?? $mission['status'],
                'created_at' => $mission['created_at'], 'finished_at' => $p['finished_at'] ?? null,
                'charged_credits' => isset($p['charged_credits']) ? (float) $p['charged_credits'] : null, 'conversation_id' => $p['conversation_id'] ?? null];
            if (count($runs) >= $limit) { break; }
        }
        return $runs;
    }

    /**
     * Ce qu'une exécution sans témoin a vraiment donné, pour l'historique, l'avis
     * de fin et le banc d'essai de l'admin :
     * - delivered / answered : fini, avec ou sans fichier ;
     * - not_done : fini, mais l'Agent dit ne pas avoir pu faire le travail ;
     * - delivered_budget : un livrable déposé, puis l'arrêt au plafond (24/09 : un
     *   briefing livré s'affichait « Arrêté au plafond ») ;
     * - budget, failed, cancelled, running.
     *
     * @return array{outcome:string, summary:string, files:int}
     */
    public static function result(MissionStore $store, array $mission): array
    {
        $files = 0;
        foreach ($store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
            if ($artifact['status'] === 'done' && (!empty($artifact['payload']['path']) || !empty($artifact['payload']['library_item_id']))) { $files++; }
        }
        $summary = self::summaryOf($store, $mission);
        $notDone = preg_match('/^(?:non fait|not done)\b/iu', $summary) === 1;
        $outcome = !empty($mission['payload']['budget_ended']) ? ($files > 0 ? 'delivered_budget' : 'budget') : match ($mission['status']) {
            // Written up in the last turn at the cap (t07): delivered, then stopped at its budget.
            'succeeded' => $notDone ? 'not_done' : (!empty($mission['payload']['final_turn']) ? 'delivered_budget' : ($files > 0 ? 'delivered' : 'answered')),
            'failed' => 'failed', 'cancelled' => 'cancelled', default => 'running',
        };
        return ['outcome' => $outcome, 'summary' => $summary, 'files' => $files];
    }

    /**
     * L'avis de fin d'une exécution de routine, une fois : son résumé d'une
     * ligne, par e-mail. Une routine « seulement s'il y a quelque chose à
     * signaler » se tait quand l'Agent n'a rien trouvé ; un échec se dit toujours.
     */
    private function notifyFinishedRuns(): void
    {
        foreach ($this->store->finishedBetween(time() - 2 * 86400, time() + 60) as $mission) {
            $triggerId = $mission['payload']['created_by_trigger'] ?? 'manual';
            if (in_array($triggerId, ['manual', 'chat', 'agent_test'], true)) { continue; }
            if ($this->store->byKey('routine_notice', $mission['workspace_id'], $mission['id'])) { continue; }
            try { $trigger = $this->store->get($triggerId, $mission['workspace_id']); }
            catch (\Throwable) { continue; }
            ['outcome' => $outcome, 'summary' => $summary] = self::result($this->store, $mission);
            // A failure is always reported, as the form promises, even with the notice turned off (r03).
            $failed = in_array($outcome, ['failed', 'not_done'], true);
            $quiet = !$failed && (($trigger['payload']['notify'] ?? true) === false
                || (($trigger['payload']['notify_only_when'] ?? false) === true && in_array($outcome, ['delivered', 'answered'], true)
                    && preg_match('/^(?:rien (?:de nouveau )?à signaler|nothing (?:new )?to report)\.?$/iu', $summary) === 1));
            $this->store->create('routine_notice', $mission['workspace_id'], $mission['owner_id'], $mission['id'],
                ['outcome' => $outcome, 'summary' => $summary, 'sent' => !$quiet], $trigger['id'], 'done');
            if (!$quiet) { $this->alerts?->finished($trigger, $mission, $outcome, $summary); }
        }
    }

    /**
     * Une exécution de routine arrivée à son plafond : personne n'est là pour
     * le relever. Elle s'arrête en gardant ce qu'elle a produit (décision du 23/09),
     * au lieu d'attendre indéfiniment.
     */
    private function endUnattendedAtBudget(): void
    {
        foreach ($this->store->withStatus('mission', 'waiting_budget') as $mission) {
            if (in_array($mission['payload']['created_by_trigger'] ?? 'manual', ['manual', 'chat'], true)) { continue; }
            try {
                [$workspace, $user] = $this->access->identities($mission);
                $this->missions->command($mission, $workspace, $user, 'cancel', [], 'budget-end:' . $mission['id']);
                $mission = $this->store->get($mission['id']);
                $mission['payload']['budget_ended'] = true;
                $this->store->save($mission);
            } catch (\Throwable $error) { error_log('routine budget end: ' . $error->getMessage()); }
        }
    }

    public function configure(WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $this->access->member($workspace, $user);
        $type = $input['type'] ?? '';
        try { new \DateTimeZone((string) ($input['timezone'] ?? 'UTC')); } catch (\Throwable) { throw new MissionException('invalid_timezone', 422); }
        if (empty($input['mandate_id'])) { throw new MissionException('bounded_mandate_required', 422); }
        if (!is_string($input['mission']['agent_id'] ?? null)) { throw new MissionException('automation_agent_required', 422); }
        if (($input['type'] ?? '') === 'event' && in_array($input['event_type'] ?? '', ['folder.document_added', 'sharepoint.document_ready'], true)) {
            $folder = ['type' => 'work_folder', 'id' => (string) ($input['folder_id'] ?? '')];
            $this->access->sources([$folder], $workspace, $user);
            if (!in_array($folder, $input['mission']['sources'] ?? [], true)) { throw new MissionException('event_folder_must_be_selected', 422); }
        }
        if (!in_array($type, ['schedule', 'event'], true) || !is_array($input['mission'] ?? null) || ($input['accept_per_run_cap'] ?? false) !== true) { throw new MissionException('trigger_consent_required', 422); }
        // Personne ne regardera : un mode qui attend une réponse ferait une
        // demande immobile plutôt qu'un automatisme.
        \AgentWork\Domain\AuthorizationMode::acceptUnattended($input['mission']['authorization_mode'] ?? null);
        if ($type === 'schedule' && (!is_int($input['interval_seconds'] ?? null) || $input['interval_seconds'] < 60)) { throw new MissionException('invalid_schedule_interval', 422); }
        if ($type === 'event' && !in_array($input['event_type'] ?? '', ['mission.succeeded', 'mission.failed', 'folder.document_added', 'sharepoint.document_ready'], true)) { throw new MissionException('event_adapter_not_published', 422); }
        $fingerprint = MissionStore::fingerprint($input);
        $existing = $this->store->byKey('trigger', (string) $workspace->getId(), (string) $user->getId() . ':' . $key);
        if ($existing) {
            if (($existing['payload']['config_fingerprint'] ?? '') !== $fingerprint) { throw new MissionException('idempotency_payload_mismatch'); }
            return $existing;
        }
        $input['config_fingerprint'] = $fingerprint;
        $row = $this->store->create('trigger', (string) $workspace->getId(), (string) $user->getId(), (string) $user->getId() . ':' . $key, $input, null, 'active');
        if ($type === 'schedule') {
            $row['next_at'] = max(time(), (int) ($input['next_at'] ?? time()));
            $row['payload']['wall_time'] = (new \DateTimeImmutable('@' . $row['next_at']))->setTimezone(new \DateTimeZone($input['timezone'] ?? 'UTC'))->format('H:i:s');
            $row = $this->store->save($row);
        }
        else { $row['next_at'] = PHP_INT_MAX; $row = $this->store->save($row); }
        return $row;
    }
    /**
     * « Lancer maintenant » : une exécution de plus, sous l'accord déjà donné,
     * sans toucher au rythme. Une erreur revient à la personne, qui est là ;
     * la routine n'est pas bloquée pour autant.
     */
    public function runNow(array $trigger, WorkspaceEntity $workspace, UserEntity $user, string $key): array
    {
        $this->access->member($workspace, $user);
        if (!$this->underDailyLimit($workspace, $trigger['workspace_id'])) { throw new MissionException('routine_daily_limit', 429); }
        if ($missing = $this->connectors?->missing($workspace, $user, $trigger['payload']['mission']['connectors'] ?? [])) {
            throw new MissionException('connector_missing', 422, __(':names is disconnected: reconnect it before running this routine.', [':names' => implode(', ', $missing)]));
        }
        $launchKey = 'run:' . $trigger['id'] . ':' . $key;
        $mission = (new MissionMandates($this->store))->admit($trigger['payload']['mandate_id'], $trigger['workspace_id'], $trigger['owner_id'], $trigger['payload']['mission'], $launchKey,
            fn () => $this->missions->create($workspace, $user, $this->runInput($trigger, $workspace), $launchKey, $trigger['id']));

        return $this->started($trigger, $mission, $workspace, $user, $launchKey);
    }

    /** Le fil de la conversation d'origine ; son échec n'arrête jamais le travail. */
    private function announce(array $trigger, array $mission): void
    {
        try { $this->thread?->announce($trigger, $mission); }
        catch (\Throwable $error) { error_log('automation thread: ' . $error->getMessage()); }
    }

    public function dispatch(): void
    {
        $this->endUnattendedAtBudget();
        $this->notifyFinishedRuns();
        foreach ($this->store->due('trigger', 100) as $trigger) {
            if ($trigger['payload']['type'] !== 'schedule') { continue; }
            $token = $this->store->claim($trigger['id']); if (!$token) { continue; }
            try {
                $trigger = $this->store->get($trigger['id']);
                $trigger['payload']['wall_time'] ??= (new \DateTimeImmutable('@' . $trigger['next_at']))->setTimezone(new \DateTimeZone($trigger['payload']['timezone'] ?? 'UTC'))->format('H:i:s');
                $next = MissionSchedule::next(
                    $trigger['next_at'],
                    $trigger['payload']['interval_seconds'],
                    $trigger['payload']['timezone'] ?? 'UTC',
                    $trigger['payload']['wall_time'],
                    $trigger['payload']['days'] ?? null,
                    $trigger['payload']['month'] ?? null,
                );
                if (time() >= $next) {
                    $trigger['status'] = 'catchup_pending'; $this->store->save($trigger); continue;
                }
                [$workspace, $user] = $this->access->identities($trigger);
                // Plafond quotidien du forfait atteint : ce rendez-vous est sauté, pas la routine.
                if (!$this->underDailyLimit($workspace, $trigger['workspace_id'])) {
                    $this->alerts?->stopped($trigger, 'routine_daily_limit');
                    $trigger['next_at'] = $next; $this->store->save($trigger); continue;
                }
                if ($this->waitsForConnector($trigger, $workspace, $user)) {
                    $trigger['next_at'] = $next; $this->store->save($trigger); continue;
                }
                $key = 'schedule:' . $trigger['id'] . ':' . $trigger['next_at'];
                $mission = (new MissionMandates($this->store))->admit($trigger['payload']['mandate_id'], $trigger['workspace_id'], $trigger['owner_id'], $trigger['payload']['mission'], $key,
                    fn () => $this->missions->create($workspace, $user, $this->runInput($trigger, $workspace), $key, $trigger['id']));
                $this->started($trigger, $mission, $workspace, $user, $key);
                $trigger['next_at'] = $next;
                // « Une seule fois » : la routine a fait son unique exécution.
                if (($trigger['payload']['once'] ?? false) === true) { $trigger['status'] = 'completed'; $trigger['next_at'] = PHP_INT_MAX; }
                $this->store->save($trigger);
            } catch (\Throwable $error) {
                $trigger = $this->store->get($trigger['id']); $trigger['status'] = 'blocked';
                $trigger['payload']['error'] = $error instanceof MissionException ? $error->reason : 'trigger_failed'; $this->store->save($trigger);
                $this->alerts?->stopped($trigger, $trigger['payload']['error']);
            } finally { $this->store->release($trigger['id'], $token); }
        }
        foreach ($this->store->due('trigger_event', 100) as $event) {
            $this->store->transaction(function () use ($event) {
              foreach ($this->store->all('trigger', $event['workspace_id']) as $trigger) {
                if (!in_array($trigger['status'], ['active', 'blocked'], true) || !self::listensTo($trigger, (string) $event['payload']['type'])) { continue; }
                if (($event['payload']['triggered'] ?? false) === true) { continue; }
                if (!$this->routineEvents()->reaches(self::folderOf($trigger), $event)) { continue; }
                $this->store->create('event_delivery', $event['workspace_id'], $trigger['owner_id'], $trigger['id'] . ':' . $event['id'], ['event_id' => $event['id']], $trigger['id']);
              }
              $event['status'] = 'done'; $this->store->save($event);
            });
        }
        foreach ($this->store->due('event_delivery', 100) as $delivery) {
            $lease = $this->store->claim($delivery['id']); if (!$lease) { continue; }
            try {
                $delivery = $this->store->get($delivery['id']);
                $trigger = $this->store->get($delivery['parent_id'], $delivery['workspace_id']);
                $event = $this->store->get($delivery['payload']['event_id'], $delivery['workspace_id']);
                if ($trigger['status'] !== 'active') { $delivery['status'] = 'blocked'; $this->store->save($delivery); continue; }
                try {
                    [$workspace, $user] = $this->access->identities($trigger);
                    // A document its owner cannot read (a colleague's, in one of the client's projects) is skipped:
                    // it used to block the whole routine, which then lost every later event (27/10).
                    $source = $event['payload']['source'] ?? null;
                    if (is_array($source) && !$this->readable($source, $workspace, $user)) {
                        $this->skip($delivery, 'source_not_readable');
                        continue;
                    }
                    if (!$this->underDailyLimit($workspace, $trigger['workspace_id'])) {
                        $this->alerts?->stopped($trigger, 'routine_daily_limit');
                        $delivery['status'] = 'skipped'; $delivery['payload']['error'] = 'routine_daily_limit'; $this->store->save($delivery); continue;
                    }
                    $since = $trigger['payload']['connector_missing_since'] ?? null;
                    $waits = $this->waitsForConnector($trigger, $workspace, $user);
                    if (($trigger['payload']['connector_missing_since'] ?? null) !== $since) { $trigger = $this->store->save($trigger); }
                    if ($waits) {
                        $delivery['status'] = 'skipped'; $delivery['payload']['error'] = 'connector_missing'; $this->store->save($delivery); continue;
                    }
                    $key = 'event:' . $trigger['id'] . ':' . $event['id'];
                    $existingMission = $this->store->byKey('mission', $trigger['workspace_id'], $trigger['owner_id'] . ':' . $key);
                    if ($existingMission) { $this->access->assert($existingMission, $workspace, $user, true); }
                    $mission = $existingMission ?? (new MissionMandates($this->store))->admit($trigger['payload']['mandate_id'], $trigger['workspace_id'], $trigger['owner_id'], $trigger['payload']['mission'], $key,
                        fn () => $this->eventMission($trigger, $workspace, $user, $event, $key));
                    $delivery['status'] = 'done'; $delivery['payload']['mission_id'] = $mission['id']; $this->store->save($delivery);
                    $this->started($trigger, $mission, $workspace, $user, $key);
                } catch (\Throwable $error) {
                    $trigger = $this->store->get($trigger['id']); $trigger['status'] = 'blocked';
                    $trigger['payload']['error'] = $error instanceof MissionException ? $error->reason : 'trigger_failed'; $this->store->save($trigger);
                    $this->alerts?->stopped($trigger, $trigger['payload']['error']);
                    $delivery = $this->store->get($delivery['id']); $delivery['status'] = 'blocked';
                    $delivery['payload']['error'] = $trigger['payload']['error']; $this->store->save($delivery);
                }
            } catch (\Throwable $error) {
                $delivery = $this->store->get($delivery['id']); $delivery['status'] = 'blocked';
                $delivery['payload']['error'] = $error instanceof MissionException ? $error->reason : 'event_delivery_failed'; $this->store->save($delivery);
            } finally { $this->store->release($delivery['id'], $lease); }
        }
    }
}
