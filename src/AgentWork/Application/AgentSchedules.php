<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Presentation\Services\AlertRecipients;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Refais ça chaque lundi » depuis le chat.
 *
 * Le chat ne fait que proposer : une carte montre l'Agent, le travail, la
 * fréquence et l'échéance. Seule la personne active l'automatisme, et c'est
 * cet accord qui devient le mandat daté sous lequel il tourne sans elle.
 */
final class AgentSchedules
{
    public const EVERY = ['hour' => 3600, 'day' => 86400, 'week' => 604800];
    /** Les rythmes du formulaire Routines. « Chaque heure » attend que l'admin puisse l'autoriser pour un Agent. */
    public const RHYTHMS = ['hour', 'day', 'weekdays', 'week', 'month', 'quarter', 'once', 'none'];
    /** What the Chat or an Agent proposes on a card; « none » (events, API) is the form's alone. */
    public const PROPOSED = ['once', 'hour', 'day', 'weekdays', 'week', 'month', 'quarter'];
    /** Trou n°11: how many months a monthly or quarterly rhythm moves on. */
    public const MONTHS = ['month' => 1, 'quarter' => 3];
    /** Les événements d'un dossier qui peuvent lancer une routine, comme les événements GitHub chez Claude. */
    /** What a routine can listen to besides its schedule, in its folder or one below it (trou n°12). */
    public const EVENTS = [
        RoutineEvents::FOLDER_DOCUMENT, RoutineEvents::SHAREPOINT_DOCUMENT, RoutineEvents::MEETING,
        RoutineEvents::APPROVED, RoutineEvents::CHANGES_REQUESTED, RoutineEvents::TASK_COMPLETED,
        RoutineEvents::FOLDER_CREATED, RoutineEvents::PROJECT_CREATED,
    ];
    private const WEEKDAYS = [1, 2, 3, 4, 5];
    private const KIND = 'schedule_proposal';
    private const DEFAULT_DAYS = 90;
    private const MAX_DAYS = 365;

    public function __construct(
        private MissionStore $store,
        private MissionAccess $access,
        private AgentDefinitions $agents,
        private MissionTriggers $triggers,
    ) {}

    /** @param array{agent_id?:mixed,task?:mixed,every?:mixed,first_run?:mixed,until?:mixed,label?:mixed,conversation_id?:mixed,sources?:mixed} $input */
    public function propose(WorkspaceEntity $workspace, UserEntity $user, array $input, string $key): array
    {
        $this->access->member($workspace, $user);
        $task = trim((string) ($input['task'] ?? ''));
        $every = (string) ($input['every'] ?? '');
        // Models often add seconds (« 2026-10-02T09:00:00 »): five refusals in a row on 01/10. They are dropped.
        $first = (string) preg_replace('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}):\d{2}(?:\.\d+)?$/D', '$1', (string) ($input['first_run'] ?? ''));
        $until = (string) ($input['until'] ?? '');
        if ($task === '' || mb_strlen($task) > 20000) { throw new MissionException('task_required', 422); }
        if (!in_array($every, self::PROPOSED, true)) {
            throw new MissionException('invalid_schedule_interval', 422);
        }
        // L'heure est celle de la personne : on la garde telle quelle, le fuseau
        // viendra de son navigateur au moment de l'accord.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $first) || \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $first) === false) {
            throw new MissionException('invalid_schedule_start', 422);
        }
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($first, 0, 10));
        // Once: the day after, so that a run started late still holds its agreement.
        if ($every === 'once') {
            $until = $start->modify('+1 day')->format('Y-m-d');
        }
        $end = $until === '' ? $start->modify('+' . self::DEFAULT_DAYS . ' days') : \DateTimeImmutable::createFromFormat('!Y-m-d', $until);
        if ($end === false || $end < $start || $end > $start->modify('+' . self::MAX_DAYS . ' days')) { throw new MissionException('invalid_schedule_end', 422); }

        $definition = $this->agents->resolveForMission((string) ($input['agent_id'] ?? ''), $workspace, $user);
        // Personne ne regardera : l'Agent doit autoriser un travail sans témoin.
        AgentDefinitions::authorizationMode($definition['definition'], null, true);

        $sources = is_array($input['sources'] ?? null) ? array_values($input['sources']) : [];
        $this->access->sources($sources, $workspace, $user);
        // The page this Routine keeps up to date (e18), read here with the person's rights.
        $page = MissionTools::pageOf(['payload' => ['document_id' => $input['document_id'] ?? null]]);
        if ($page !== null) { $this->access->sources([['type' => 'library_item', 'id' => $page]], $workspace, $user); }
        $label = trim((string) ($input['label'] ?? ''));
        // Ce que chaque exécution peut dépenser : le montant donné, sinon l'estimation d'une exécution, bornée au
        // solde du jour (au-dessus, l'exécution serait refusée).
        $cap = isset($input['credit_cap']) ? self::cap($input['credit_cap']) : max(1.0, min(
            (float) ceil(MissionPreparations::estimate($definition, $task, $this->store)),
            MissionBilling::available($workspace) ?? PHP_FLOAT_MAX,
        ));
        $payload = [
            'agent_id' => $definition['id'], 'agent' => $definition['definition']['name'], 'task' => $task,
            'label' => mb_substr($label !== '' ? $label : $task, 0, 120), 'every' => $every, 'first_run' => $first,
            'until' => $end->format('Y-m-d'), 'sources' => $sources, 'credit_cap' => $cap,
            'conversation_id' => is_string($input['conversation_id'] ?? null) ? $input['conversation_id'] : null,
            'expires_at' => time() + 7 * 86400,
        ] + ($page !== null ? ['document_id' => $page] : []);
        $payload['fingerprint'] = MissionStore::fingerprint(array_diff_key($payload, ['expires_at' => true]));
        $row = $this->store->create(self::KIND, (string) $workspace->getId(), (string) $user->getId(), (string) $user->getId() . ':' . $key, $payload, status: 'active');
        if ($row['payload']['fingerprint'] !== $payload['fingerprint']) { throw new MissionException('idempotency_payload_mismatch'); }

        return $this->present($row);
    }

    public function read(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        return $this->present($this->record($id, $workspace, $user));
    }

    /** L'accord de la personne : l'automatisme et son mandat naissent ici, jamais ailleurs. */
    public function accept(string $id, WorkspaceEntity $workspace, UserEntity $user, string $timezone, mixed $creditCap = null): array
    {
        $row = $this->record($id, $workspace, $user);
        if ($row['status'] === 'accepted') { return $this->present($row); }
        if ($row['status'] !== 'active' || $row['payload']['expires_at'] <= time()) { throw new MissionException('schedule_proposal_expired', 409); }
        try { $zone = new \DateTimeZone($timezone); } catch (\Throwable) { throw new MissionException('invalid_timezone', 422); }
        // Le budget par exécution que la personne signe en activant ; il entre dans le
        // mandat, et aucune exécution ne le dépasse ni ne l'étend seule.
        $cap = self::cap($creditCap ?? $row['payload']['credit_cap'] ?? null);

        $this->assertActiveLimit($workspace);
        $p = $row['payload'];
        $first = new \DateTimeImmutable($p['first_run'], $zone);
        [$interval, $month, $rhythm] = self::rhythm($p['every'], $first);
        $next = $first->getTimestamp();
        if (isset($rhythm['once']) && $next <= time()) {
            throw new MissionException('invalid_schedule_start', 422);
        }
        // Une première heure déjà passée, ou un samedi pour les jours ouvrés, glisse à la prochaine occurrence.
        $days = $rhythm['days'] ?? null;
        $weekday = static fn (int $moment): int
            => (int) (new \DateTimeImmutable('@' . $moment))->setTimezone($zone)->format('N');
        while ($next <= time() || ($days !== null && !in_array($weekday((int) $next), $days, true))) {
            $next = MissionSchedule::next($next, $interval, $timezone, null, $days, $month);
        }
        $ends = (new \DateTimeImmutable($p['until'] . ' 23:59:59', $zone))->getTimestamp();
        if ($ends <= $next) { throw new MissionException('invalid_schedule_end', 422); }

        $mission = ['agent_id' => $p['agent_id'], 'prompt' => $p['task'], 'sources' => $p['sources'], 'credit_cap' => $cap]
            + ($p['conversation_id'] !== null ? ['conversation_id' => $p['conversation_id']] : [])
            // Each run writes in that page, under the Routine's name (e18).
            + (isset($p['document_id']) ? ['document_id' => $p['document_id'], 'routine_label' => $p['label']] : []);
        $mandate = (new MissionMandates($this->store))->create((string) $workspace->getId(), (string) $user->getId(),
            ['accepted' => true, 'expires_at' => $ends, 'mission' => $mission], 'schedule:' . $row['id']);
        $trigger = $this->triggers->configure($workspace, $user, [
            'type' => 'schedule', 'interval_seconds' => $interval, 'timezone' => $timezone, 'next_at' => $next,
            'mandate_id' => $mandate['id'], 'accept_per_run_cap' => true, 'mission' => $mission,
            'label' => $p['label'], 'agent' => $p['agent'], 'proposal_id' => $row['id'],
        ] + $rhythm, 'schedule:' . $row['id']);

        $row['status'] = 'accepted';
        $row['payload']['trigger_id'] = $trigger['id'];
        $row['payload']['credit_cap'] = $cap;

        return $this->present($this->store->save($row));
    }

    /**
     * Une routine créée depuis la page Routines. La personne remplit le
     * formulaire et l'enregistre : c'est son accord, et le mandat naît ici.
     *
     * @param array{name?:mixed,task?:mixed,agent_id?:mixed,folder_id?:mixed,schedule?:mixed,credit_cap?:mixed,notify?:mixed,connectors?:mixed} $input
     */
    public function createRoutine(WorkspaceEntity $workspace, UserEntity $user, array $input, string $timezone, string $key): array
    {
        // Une routine proposée par le chat et reprise dans le formulaire : la proposition est acceptée par là.
        $proposal = is_string($input['proposal_id'] ?? null) ? $this->record($input['proposal_id'], $workspace, $user) : null;
        if ($proposal !== null && $proposal['status'] !== 'active') { throw new MissionException('schedule_proposal_expired', 409); }
        // What the form doesn't show stays as the chat proposed it (r04): the conversation the results
        // come back to, the page the Routine writes in, the other sources and the end date.
        $p = $proposal['payload'] ?? [];
        $routine = $this->routine($workspace, $user, $input, $timezone,
            is_string($p['conversation_id'] ?? null) ? $p['conversation_id'] : null,
            MissionTools::pageOf(['payload' => ['document_id' => $p['document_id'] ?? null]]),
            array_values(array_filter($p['sources'] ?? [], static fn ($s) => is_array($s) && ($s['type'] ?? '') !== 'work_folder')),
            isset($p['until']) ? (new \DateTimeImmutable($p['until'] . ' 23:59:59', new \DateTimeZone($timezone)))->getTimestamp() : null);
        $this->assertActiveLimit($workspace);
        $mandate = (new MissionMandates($this->store))->create((string) $workspace->getId(), (string) $user->getId(),
            ['accepted' => true, 'expires_at' => $routine['expires_at'], 'mission' => $routine['mission']], 'routine:' . $key);
        $trigger = $this->triggers->configure($workspace, $user, $routine['trigger'] + ['mandate_id' => $mandate['id']], 'routine:' . $key);
        if ($proposal !== null) {
            $proposal['status'] = 'accepted'; $proposal['payload']['trigger_id'] = $trigger['id'];
            $proposal['payload']['credit_cap'] = $routine['mission']['credit_cap'];
            $this->store->save($proposal);
        }

        return $this->withApiToken($trigger, ($input['api'] ?? false) === true, false);
    }

    /**
     * Modifier une routine, y compris une routine proposée par le chat. Ce qui
     * part change : c'est un nouvel accord, l'ancien est retiré. La conversation
     * où reviennent ses résultats ne change pas.
     */
    public function updateRoutine(string $id, WorkspaceEntity $workspace, UserEntity $user, array $input, string $timezone, string $key): array
    {
        $trigger = $this->ownRoutine($id, $workspace, $user);
        $conversation = $trigger['payload']['mission']['conversation_id'] ?? null;
        // A page's Routine stays that page's (e18): the form doesn't show the page, so it can't drop it.
        $page = MissionTools::pageOf(['payload' => ['document_id' => $trigger['payload']['mission']['document_id'] ?? null]]);
        // The sources a chat proposal brought besides the folder: the form doesn't show them either.
        $kept = array_values(array_filter($trigger['payload']['mission']['sources'] ?? [], static fn ($s) => is_array($s) && ($s['type'] ?? '') !== 'work_folder'));
        $routine = $this->routine($workspace, $user, $input, $timezone, is_string($conversation) ? $conversation : null, $page, $kept);
        // A blocked or finished routine starts again when saved: that counts in the plan's limit, as a new one does (r01).
        if (!in_array($trigger['status'], ['active', 'disabled'], true)) { $this->assertActiveLimit($workspace); }
        $mandate = (new MissionMandates($this->store))->create((string) $workspace->getId(), (string) $user->getId(),
            ['accepted' => true, 'expires_at' => $routine['expires_at'], 'mission' => $routine['mission']], 'routine-edit:' . $id . ':' . $key);
        $previous = $this->store->get((string) $trigger['payload']['mandate_id'], (string) $workspace->getId());
        if ($previous['id'] !== $mandate['id'] && $previous['status'] === 'active') { $previous['status'] = 'revoked'; $this->store->save($previous); }

        unset($trigger['payload']['error']);
        $trigger['payload'] = [...$trigger['payload'], ...$routine['trigger'], 'mandate_id' => $mandate['id']];
        $api = ($input['api'] ?? false) === true;
        $trigger['payload']['wall_time'] = (new \DateTimeImmutable('@' . $routine['trigger']['next_at']))->setTimezone(new \DateTimeZone($timezone))->format('H:i:s');
        $trigger['next_at'] = $routine['trigger']['next_at'];
        // Une routine arrêtée par une erreur ou terminée repart ; une routine en pause y reste.
        // Repartir compte dans la limite du forfait, comme une création (r01).
        if ($trigger['status'] !== 'disabled') { $trigger['status'] = 'active'; }
        if (!$api) { unset($trigger['payload']['api']); }

        return $this->withApiToken($this->store->save($trigger), $api, ($input['api_regenerate'] ?? false) === true);
    }

    /**
     * « Appeler via l'API » : un jeton propre à la routine, montré une seule fois
     * à l'enregistrement. Seule son empreinte est gardée.
     */
    private function withApiToken(array $trigger, bool $wanted, bool $regenerate): array
    {
        if (!$wanted || (isset($trigger['payload']['api']['token_hash']) && !$regenerate)) { return $trigger; }
        $token = 'awr_' . bin2hex(random_bytes(24));
        $trigger['payload']['api'] = ['token_hash' => hash('sha256', $token), 'hint' => substr($token, -4), 'created_at' => time()];
        $trigger = $this->store->save($trigger);
        $trigger['api_token'] = $token;

        return $trigger;
    }

    /**
     * « Prolonger » : le même travail sous un nouvel accord d'un an. La routine
     * reprend à son prochain rendez-vous, sans rattraper ceux qu'elle a manqués.
     */
    public function renewRoutine(string $id, WorkspaceEntity $workspace, UserEntity $user, string $key): array
    {
        $trigger = $this->ownRoutine($id, $workspace, $user);
        $mandate = (new MissionMandates($this->store))->create((string) $workspace->getId(), (string) $user->getId(),
            ['accepted' => true, 'expires_at' => time() + self::MAX_DAYS * 86400, 'mission' => $trigger['payload']['mission']], 'routine-renew:' . $id . ':' . $key);
        $previous = $this->store->get((string) $trigger['payload']['mandate_id'], (string) $workspace->getId());
        if ($previous['id'] !== $mandate['id'] && $previous['status'] === 'active') { $previous['status'] = 'revoked'; $this->store->save($previous); }

        unset($trigger['payload']['error']);
        $trigger['payload']['mandate_id'] = $mandate['id'];
        $next = (int) $trigger['next_at'];
        for ($i = 0; $next <= time() && $i < 1000; $i++) {
            $next = MissionSchedule::next(
                $next,
                (int) $trigger['payload']['interval_seconds'],
                $trigger['payload']['timezone'] ?? 'UTC',
                $trigger['payload']['wall_time'] ?? null,
                $trigger['payload']['days'] ?? null,
                $trigger['payload']['month'] ?? null,
            );
        }
        $trigger['next_at'] = $next;
        if (in_array($trigger['status'], ['blocked', 'catchup_pending'], true)) { $trigger['status'] = 'active'; }

        return $this->store->save($trigger);
    }

    /**
     * A proposal's rhythm (trou n°11): its interval, and for a monthly or quarterly one the first run's day
     * (past the 28th, the last one) and what the routine keeps of it. A repeated reminder counts the same way.
     *
     * @return array{0:int,1:array{every:int,day:int}|null,2:array<string,mixed>}
     */
    public static function rhythm(string $every, \DateTimeImmutable $first): array
    {
        $time = $first->format('H:i');
        if ($every === 'once') {
            $schedule = ['every' => 'once', 'time' => $time, 'date' => $first->format('Y-m-d')];

            return [86400, null, ['once' => true, 'schedule' => $schedule]];
        }
        if ($every === 'weekdays') {
            return [86400, null, ['days' => self::WEEKDAYS, 'schedule' => ['every' => 'weekdays', 'time' => $time]]];
        }
        if (!isset(self::MONTHS[$every])) {
            return [self::EVERY[$every], null, []];
        }
        $day = (int) $first->format('j');
        $month = ['every' => self::MONTHS[$every], 'day' => $day > 28 ? 0 : $day];

        return [86400, $month, [
            'month' => $month,
            'schedule' => ['every' => $every, 'time' => $time, 'month_day' => $month['day']],
        ]];
    }

    /** Le nombre de routines actives que le forfait permet dans l'espace. */
    public function assertActiveLimit(WorkspaceEntity $workspace): void
    {
        $limits = MissionTriggers::planLimits($workspace);
        if ($limits === null) { return; }
        $active = 0;
        foreach ($this->store->all('trigger', (string) $workspace->getId()) as $trigger) {
            if ($trigger['status'] === 'active' && ($trigger['payload']['mission']['agent_id'] ?? null) !== null) { $active++; }
        }
        if ($active >= $limits->maxActive) { throw new MissionException('routine_limit_reached', 409); }
    }

    private function ownRoutine(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->member($workspace, $user);
        $trigger = $this->store->get($id, (string) $workspace->getId());
        if ($trigger['kind'] !== 'trigger' || $trigger['owner_id'] !== (string) $user->getId() || $trigger['status'] === 'deleted'
            || ($trigger['payload']['type'] ?? '') !== 'schedule') { throw new MissionException('trigger_not_found', 404); }

        return $trigger;
    }

    /** Ce que le formulaire décrit, vérifié comme au lancement : l'Agent, le dossier, le rythme, le budget. */
    /**
     * @param list<array<string,mixed>> $extraSources sources kept from a chat proposal, besides the form's folder
     * @param int|null $until a chat proposal's end date, earlier than the year a form routine gets
     */
    private function routine(WorkspaceEntity $workspace, UserEntity $user, array $input, string $timezone, ?string $conversation = null, ?string $page = null, array $extraSources = [], ?int $until = null): array
    {
        $this->access->member($workspace, $user);
        $name = trim((string) ($input['name'] ?? ''));
        $task = trim((string) ($input['task'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) { throw new MissionException('routine_name_required', 422); }
        if ($task === '' || mb_strlen($task) > 20000) { throw new MissionException('task_required', 422); }
        try { $zone = new \DateTimeZone($timezone); } catch (\Throwable) { throw new MissionException('invalid_timezone', 422); }

        $definition = $this->agents->resolveForMission((string) ($input['agent_id'] ?? ''), $workspace, $user);
        // Personne ne regardera : l'Agent doit être « Automatisable ».
        AgentDefinitions::authorizationMode($definition['definition'], null, true);
        $automation = AgentDefinitions::automation($definition['definition']);
        $folder = trim((string) ($input['folder_id'] ?? ''));
        $sources = [...($folder !== '' ? [['type' => 'work_folder', 'id' => $folder]] : []), ...$extraSources];
        $this->access->sources($sources, $workspace, $user);
        // Sans montant donné : trois fois l'estimation d'une exécution (décision du 23/09),
        // borné au solde du jour comme le fait le chat, sinon l'exécution serait refusée.
        // Jamais au-dessus du maximum que l'admin a fixé pour cet Agent.
        $given = $input['credit_cap'] ?? null;
        $available = MissionBilling::available($workspace);
        $max = $automation['max_credits'] ?? PHP_FLOAT_MAX;
        $cap = $given !== null && $given !== '' ? self::cap($given)
            : max(1.0, min((float) ceil(3 * MissionPreparations::estimate($definition, $task, $this->store)), $available ?? PHP_FLOAT_MAX, $max));
        if ($cap > $max) { throw new MissionException('credit_cap_above_agent_max', 422); }
        // A monthly or quarterly rhythm (trou n°11), or null: null clears it when a routine changes rhythm.
        [$schedule, $next, $interval, $days, $once, $month] = self::firstRun($input['schedule'] ?? null, $zone);
        // « Chaque heure » coûte vingt-quatre exécutions par jour : l'admin l'ouvre Agent par Agent.
        if ($schedule['every'] === 'hour' && !$automation['hourly']) { throw new MissionException('hourly_not_allowed', 422); }
        // « Ajouter un autre déclencheur » : un événement du dossier choisi, ou l'API.
        $events = $input['events'] ?? [];
        if (!is_array($events) || !array_is_list($events) || array_diff($events, self::EVENTS)) { throw new MissionException('invalid_routine_event', 422); }
        $events = array_values(array_unique($events));
        if ($events !== [] && $folder === '') { throw new MissionException('event_folder_must_be_selected', 422); }
        if ($schedule['every'] === 'none' && $events === [] && ($input['api'] ?? false) !== true) { throw new MissionException('routine_trigger_required', 422); }
        // Who else is told (trou n°9): only with a folder, whose readers they must be when it is sent.
        $recipients = self::recipients($input['recipients'] ?? null);
        if ($recipients === null) {
            throw new MissionException('invalid_alert_recipients', 422);
        }
        if ($recipients !== [] && $folder === '') {
            throw new MissionException('alert_recipients_need_folder', 422);
        }

        // Les connecteurs choisis : seulement parmi ceux que l'admin permet à cet Agent.
        $connectors = $input['connectors'] ?? [];
        if (!is_array($connectors) || !array_is_list($connectors) || count($connectors) > 50 || array_filter($connectors, static fn ($c) => !is_string($c))
            || array_diff($connectors, $definition['definition']['connectors'] ?? [])) { throw new MissionException('connector_not_allowed', 422); }
        $mission = ['agent_id' => $definition['id'], 'prompt' => $task, 'sources' => $sources, 'credit_cap' => $cap]
            + ($connectors !== [] ? ['connectors' => array_values(array_unique($connectors))] : [])
            + ($conversation !== null ? ['conversation_id' => $conversation] : [])
            + ($page !== null ? ['document_id' => $page, 'routine_label' => $name] : []);
        $expires = $once ? $next + 86400 : time() + self::MAX_DAYS * 86400;
        if ($until !== null && !$once) {
            if ($until <= $next) { throw new MissionException('invalid_schedule_end', 422); }
            $expires = min($expires, $until);
        }

        return ['mission' => $mission, 'expires_at' => $expires, 'trigger' => [
            'type' => 'schedule', 'interval_seconds' => $interval, 'timezone' => $timezone, 'next_at' => $next,
            'accept_per_run_cap' => true, 'mission' => $mission, 'label' => $name, 'agent' => $definition['definition']['name'],
            'schedule' => $schedule, 'days' => $days, 'month' => $month, 'once' => $once, 'events' => $events,
            'notify' => ($input['notify'] ?? true) !== false,
            // Pour une routine qui surveille une condition : rien à signaler, pas d'avis.
            'notify_only_when' => ($input['notify_only_when'] ?? false) === true,
            'recipients' => $recipients,
        ]];
    }

    /** @return list<string>|null the routine's « Also tell » entries, or null when the form sent something else */
    private static function recipients(mixed $input): ?array
    {
        $entries = $input ?? [];
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > AlertRecipients::MAX) {
            return null;
        }
        foreach ($entries as $entry) {
            if (!is_string($entry) || preg_match(AlertRecipients::ENTRY, $entry) !== 1) {
                return null;
            }
        }

        return array_values(array_unique($entries));
    }

    /**
     * La première exécution d'un rythme du formulaire, dans le fuseau de la personne.
     *
     * @return array{0:array<string,mixed>,1:int,2:int,3:list<int>|null,4:bool,5:array{every:int,day:int}|null}
     * @SuppressWarnings(PHPMD.StaticAccess) MissionSchedule is the schedules' own arithmetic
     */
    private static function firstRun(mixed $schedule, \DateTimeZone $zone): array
    {
        $schedule = is_array($schedule) ? $schedule : [];
        $every = (string) ($schedule['every'] ?? '');
        $time = (string) ($schedule['time'] ?? '');
        if (!in_array($every, self::RHYTHMS, true)) { throw new MissionException('invalid_schedule_interval', 422); }
        // Sans planification : la routine ne part que sur un événement ou par l'API.
        if ($every === 'none') { return [['every' => 'none'], PHP_INT_MAX, 86400, null, false, null]; }
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) { throw new MissionException('invalid_schedule_start', 422); }
        $now = new \DateTimeImmutable('now', $zone);

        if ($every === 'once') {
            $date = (string) ($schedule['date'] ?? '');
            $at = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time, $zone) : false;
            if ($at === false || $at <= $now) { throw new MissionException('invalid_schedule_start', 422); }
            $schedule = ['every' => 'once', 'time' => $time, 'date' => $date];

            return [$schedule, $at->getTimestamp(), 86400, null, true, null];
        }

        if ($every === 'hour') {
            // À la minute choisie de chaque heure : « 09:15 » part à 10:15, 11:15…
            $minute = (int) substr($time, 3, 2);
            $at = $now->setTime((int) $now->format('H'), $minute);
            if ($at <= $now) { $at = $at->modify('+1 hour'); }
            return [['every' => 'hour', 'time' => $time], $at->getTimestamp(), 3600, null, false, null];
        }
        if ($every === 'month' || $every === 'quarter') {
            // Trou n°11: a day from 1 to 28, or 0 for the month's last; a quarter is a calendar one.
            $monthDay = (int) ($schedule['month_day'] ?? 1);
            if ($monthDay < 0 || $monthDay > 28) {
                throw new MissionException('invalid_schedule_start', 422);
            }
            $month = ['every' => $every === 'quarter' ? 3 : 1, 'day' => $monthDay];
            $at = MissionSchedule::monthly($now, $month, $time . ':00', $zone, false);

            $schedule = ['every' => $every, 'time' => $time, 'month_day' => $monthDay];

            return [$schedule, $at, 86400, null, false, $month];
        }
        $weekday = (int) ($schedule['weekday'] ?? 1);
        if ($every === 'week' && ($weekday < 1 || $weekday > 7)) { throw new MissionException('invalid_schedule_start', 422); }
        $days = match ($every) { 'weekdays' => self::WEEKDAYS, 'week' => [$weekday], default => null };
        $day = $now;
        for ($i = 0; $i < 9; $i++, $day = $day->modify('+1 day')) {
            $at = new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $time, $zone);
            if ($at > $now && ($days === null || in_array((int) $at->format('N'), $days, true))) { break; }
        }

        return [['every' => $every, 'time' => $time] + ($every === 'week' ? ['weekday' => $weekday] : []),
            $at->getTimestamp(), $every === 'week' ? 604800 : 86400,
            $every === 'weekdays' ? self::WEEKDAYS : null, false, null];
    }

    public function decline(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $row = $this->record($id, $workspace, $user);
        if ($row['status'] === 'active') { $row['status'] = 'declined'; $row = $this->store->save($row); }

        return $this->present($row);
    }

    /**
     * Un budget par exécution, en crédits. Le solde n'est pas vérifié ici : il sera
     * celui du jour de chaque exécution, que MissionService::create contrôle alors.
     */
    private static function cap(mixed $value): float
    {
        $cap = filter_var($value, FILTER_VALIDATE_FLOAT);
        if ($cap === false || !is_finite($cap) || $cap <= 0) { throw new MissionException('invalid_credit_cap', 422); }
        return $cap;
    }

    private function record(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $this->access->member($workspace, $user);
        $row = $this->store->get($id, (string) $workspace->getId());
        if ($row['kind'] !== self::KIND || $row['owner_id'] !== (string) $user->getId()) { throw new MissionException('schedule_proposal_not_found', 404); }

        return $row;
    }

    private function present(array $row): array
    {
        $p = $row['payload'];
        $trigger = isset($p['trigger_id']) ? $this->store->get($p['trigger_id'], $row['workspace_id']) : null;

        return ['id' => $row['id'], 'status' => $row['status'], 'agent' => $p['agent'], 'agent_id' => $p['agent_id'], 'task' => $p['task'], 'label' => $p['label'],
            'every' => $p['every'], 'first_run' => $p['first_run'], 'until' => $p['until'], 'credit_cap' => isset($p['credit_cap']) ? (float) $p['credit_cap'] : null,
            'automation' => $trigger ? ['id' => $trigger['id'], 'status' => $trigger['status'], 'next_at' => $trigger['next_at'] < PHP_INT_MAX ? $trigger['next_at'] : null] : null,
            // The page it keeps up to date (e18), for the card to say so.
            'document_id' => $p['document_id'] ?? null,
            // Its folder, for the Routines form to start from (r04).
            'folder_id' => array_values(array_filter($p['sources'] ?? [], static fn ($s) => ($s['type'] ?? '') === 'work_folder'))[0]['id'] ?? null];
    }
}
