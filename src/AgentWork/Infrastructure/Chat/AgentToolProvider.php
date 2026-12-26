<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Chat;

use AgentWork\Application\{AgentDefinitions, AgentReminders, AgentSchedules, MissionArtifacts, MissionContext};
use AgentWork\Application\MissionPreparations;
use AgentWork\Application\MissionService;
use AgentWork\Application\MissionUploads;
use AgentWork\Application\{PortiaAccess, SpokenBudget};
use File\Domain\Entities\AbstractFileEntity;
use File\Infrastructure\FileService;
use Laminas\Diactoros\{Stream, UploadedFile};
use AgentWork\Domain\{AuthorizationMode, MissionException, Provider};
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Application\Services\AnnouncedHandover;
use Ai\Domain\Entities\{ConversationEntity, MessageEntity};
use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Ai\Infrastructure\Services\Tools\SplitToolInstructionsProviderInterface;
use Ai\Infrastructure\Services\Tools\SystemContextSplit;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Ai\Infrastructure\Services\Tools\ToolInstructionsProviderInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * L'Agent comme capacité du chat.
 *
 * La personne reste dans sa conversation. Quand une demande exige d'agir,
 * le LLM du chat appelle `call_agent` ; selon le mode choisi, le travail
 * attend son accord ou part aussitôt, et ce qu'il produit revient ici au
 * tour suivant.
 */
final class AgentToolProvider implements DynamicToolProviderInterface, SplitToolInstructionsProviderInterface
{
    /** Les travaux relus pour le chat : les plus récents suffisent. */
    private const MAX_WORK = 5;
    /** Files of the conversation an Agent is given, those of the message first. */
    private const MAX_FILES = 10;
    private const MAX_ANSWER = 4000;

    private ?int $memoFor = null;

    /** @var null|array{0:UserEntity,1:WorkspaceEntity,2:list<array<string,mixed>>} */
    private ?array $memo = null;

    /**
     * The brand kit of a client folder, for the Agent: a text block and the kit's files as
     * library sources. Only files still linked to the folder go: a file taken out of the
     * folder must not ride along through the kit.
     *
     * @return null|array{text: string, sources: list<array{type: string, id: string}>}
     */
    private function brandKit(string $folderId, WorkspaceEntity $workspace): ?array
    {
        if (!$this->folders) { return null; }
        try { $folder = $this->folders->ofId(new \Shared\Domain\ValueObjects\Id($folderId)); } catch (\Throwable) { return null; }
        $sameWorkspace = $folder !== null && (string) $folder->getWorkspace()->getId() === (string) $workspace->getId();
        // A folder works under its Projet's brand.
        $folder = $sameWorkspace ? $folder->getRootProject() : null;
        if ($folder === null) {
            return null;
        }
        $kit = $folder->getBrandKit();
        if (\WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::isEmpty($kit)) { return null; }
        $linked = [];
        foreach ($folder->getLinks() as $link) {
            if ($link->getType() === \WorkFolder\Domain\ValueObjects\WorkFolderLinkType::LIBRARY_ITEM) { $linked[strtolower((string) $link->getResourceId())] = true; }
        }
        $kit['files'] = array_values(array_filter($kit['files'], fn ($file) => isset($linked[$file['id']])));
        return ['text' => \WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::describe($kit, $folder->getName()),
            'sources' => array_map(fn ($file) => ['type' => 'library_item', 'id' => $file['id']], $kit['files'])];
    }

    /** Whether the Agent's sheet sets « Library: no access »; an Agent that cannot be resolved counts as closed. */
    private function libraryClosed(string $agentId, WorkspaceEntity $workspace, UserEntity $user): bool
    {
        try {
            $agent = $this->agents->resolveForMission($agentId, $workspace, $user);
        } catch (\Throwable) {
            return true;
        }
        $settings = $agent['definition']['portia_access'] ?? null;

        return (new PortiaAccess(is_array($settings) ? $settings : null))->closes('library');
    }

    public const NO_PROCESS = 'PROCESSES: in this conversation you cannot create or change a process (a workflow). There is no '
        . 'page, menu or setting where a process is created: never mention one, whatever another rule says about pages. '
        . 'The only way: in a shared workspace, its owner (or a person the owner allowed) describes the process to you in the '
        . 'Chat. When the person asks for a process, answer exactly that in one or two sentences.';

    public function __construct(
        private RuntimeProfile $profile,
        private AgentDefinitions $agents,
        private MissionPreparations $preparations,
        private MissionService $missions,
        private MissionStore $store,
        private ?MissionUploads $uploads = null,
        private ?FileService $files = null,
        private ?AgentSchedules $schedules = null,
        private ?\AgentWork\Application\MissionAccess $access = null,
        private ?\AgentWork\Application\McpForAgents $mcp = null,
        private ?\WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface $folders = null,
        private ?\AgentWork\Application\AgentConnectors $connectors = null,
        private ?\AgentWork\Application\ProcessSheet $processSheets = null,
        private ?\Presentation\Services\ProcessActions $processActions = null,
        private ?MissionArtifacts $artifacts = null,
        private ?AgentReminders $reminders = null,
    ) {
    }

    public function getToolsForMessage(MessageEntity $message): iterable
    {
        // The owner of a shared workspace makes its Agents by talking (14/11): the chat writes the sheet.
        if ($this->makesAgents($message)) { yield AgentSheetTool::KEY => new AgentSheetTool($this->agents, $this->connectors); }
        // Any member writes a savoir-faire by talking (lot 7, 15/11), where Agents run.
        if ($this->makesSavoirFaire($message)) { yield SavoirFaireSheetTool::KEY => new SavoirFaireSheetTool(); }
        // The owner sets up a whole process by talking (lot 1, 15/11): one sheet, its Agents and method made with it.
        if ($this->processSheets && $this->makesProcesses($message)) { yield ProcessSheetTool::KEY => new ProcessSheetTool($this->processSheets, $this->processActions); }
        // A temporary conversation leaves no trace, a reminder would.
        if ($this->reminders !== null && !$message->getConversation()->isTemporary()) {
            yield RemindTool::KEY => new RemindTool($this->reminders);
        }
        $context = $this->context($message);
        if ($context === null) { return; }

        yield CallAgentTool::KEY => new CallAgentTool($this, $context[2]);
        if ($this->schedules) { yield ScheduleAgentTool::KEY => new ScheduleAgentTool($this, $context[2]); }
    }

    /** Our tools need the message to be rebuilt: a resumed turn lists them again first. */
    public function find(string $key): ?ToolInterface
    {
        return null;
    }

    public function owns(string $key): bool
    {
        return in_array($key, [
            RemindTool::KEY, CallAgentTool::KEY, ScheduleAgentTool::KEY,
            AgentSheetTool::KEY, SavoirFaireSheetTool::KEY, ProcessSheetTool::KEY,
        ], true);
    }

    public function instructionsFor(MessageEntity $message): ?string
    {
        $all = $this->splitInstructionsFor($message)->all();

        return $all !== [] ? implode("\n\n", $all) : null;
    }

    public function splitInstructionsFor(MessageEntity $message): SystemContextSplit
    {
        $context = $this->context($message);
        // Recette 13/12: in a personal workspace the Chat sent the person to « the dedicated page »
        // to create a process; no page creates one.
        $noProcess = $this->processSheets && !$message->getConversation()->isTemporary() && !$this->makesProcesses($message)
            ? [self::NO_PROCESS] : [];
        if ($context === null) { return new SystemContextSplit($noProcess); }
        [$user, $workspace, $agents] = $context;

        $lines = [];
        foreach ($agents as $agent) {
            $about = trim($agent['description'] !== '' ? $agent['description'] : $agent['usage']);
            $reach = $this->reach($agent, $workspace, $user);
            // « Quand le proposer » et « Quand ne pas le proposer » de sa fiche (28/09, t10).
            $use = trim((string) ($agent['usage'] ?? ''));
            $avoid = trim((string) ($agent['avoid'] ?? ''));
            $lines[] = '- ' . $agent['id'] . ' — ' . $agent['name'] . ($about !== '' ? ' : ' . $about : '')
                . ($use !== '' && $use !== $about ? ' Use for: ' . $use : '')
                . ($avoid !== '' ? ' Not for: ' . $avoid : '')
                . ($reach !== [] ? ' Can use: ' . implode(', ', $reach) . '.' : '');
        }
        // 28/09 (t10) : règle écrite d'après le jeu d'essai tests/Delegation/cases.json ;
        // la remesurer avec bin/evaluate-delegation.php après chaque changement.
        $static = ['AGENTS: you can hand work to one of these Agents with the call_agent tool. Decide who does it:'
            . "\n- Do it yourself when it fits in one reply with your own tools: an answer, a text, a translation, a script, "
            . 'one image or a few, one short clip, a voice-over, a one- or two-page PDF or document, a quick web search, '
            . 'reading a page, a video or a file, sending one e-mail.'
            . "\n- Hand it to the Agent that fits as soon as one of these is true: it needs several dependent steps "
            . '(research then synthesis; script then shots then editing); the deliverable is composed (an edited video or spot, '
            . 'a sourced study or benchmark, a slide deck, a formatted client report, several files); it requires creating or organizing a project or folder in Portia when an Agent can act in Portia; it would take you more than '
            . 'two or three tool calls (comparing many sources, prices or competitors).'
            // 27/09 : sans cette liste, le chat refusait de confier une demande
            // qui passe par une connexion MCP de l'espace, qu'il ne voit pas lui-même.
            // 28/09 (t22) : le chat utilise lui-même les connexions MCP ; « Can use » dit ce que l'Agent aura pendant son travail.
            . "\n" . '- The connections listed after an Agent are those it can use during its work; you can use the workspace\'s connections yourself too.'
            // 28/09 : un livre blanc « sur la vidéo » partait vers l'Agent vidéo.
            . "\n- Choose the Agent by what must be delivered, not by the subject: a written document about video goes to an Agent that writes, "
            . 'never to the video Agent; a video about a report goes to the video Agent.'
            // 28/09 : la note « selon notre charte » était rédigée par le chat, qui n'a pas la charte.
            . "\n- A deliverable that must follow the agency's charter, a house template or a method an Agent carries (see « Use for ») "
            . 'goes to that Agent: you do not have its charter, so do not write it yourself.'
            . "\n- Never start an Agent's work yourself (for example a series of web searches to build a comparison, or searching the person's files "
            . 'to write a client report): hand it over at once. '
            . 'When details are missing for work that belongs to an Agent, hand it over anyway with what you know; the Agent asks what it needs. '
            . 'Examples: « compare the prices of ten competitors » → an Agent; « a 20-second spot » → the video Agent; '
            . '« ten slides for the client » → an Agent; « write the script of a spot » → you; « an image for my post » → you.'
            // agent-08, 02/10 : Flash Lite lisait huit connecteurs, puis créait le document lui-même dans Drive.
            . "\n- A document to be laid out to the agency's charter for a client (a note, a report on their results): hand it to the Agent "
            . 'that carries the charter straight away, before reading any file or connector: the Agent reads them itself. '
            . 'Never write such a document yourself, in the chat or in the person\'s files (Drive, Notion).'
            . "\n" . implode("\n", $lines)
            // 25/09 : le chat parle en chef d'équipe (Atoms) ; la consigne et le suivi s'affichent sous son texte.
            . "\nAfter calling it, say in one or two plain sentences, as a colleague would, "
            . "what you hand to which Agent "
            . 'and what comes next. Do not describe cards or buttons. '
            // 26/09 : la personne doit sentir qu'elle parle à des humains, pas à un outil de développement.
            . 'Never say you cannot do what you are handing over. '
            . 'If the result says "awaiting_confirmation", add that they can start it with « Lancer » below. '
            . 'Never claim the work is done before its result appears, and never do the Agent\'s work yourself. '
            // t26, 02/10 : Flash Lite a écrit « Je confie… au Studio vidéo » sans rien lancer.
            . 'That sentence only ever follows a call_agent result in this same turn: if you have not called it, call it now rather than announce it. '
            . 'The Agent never spends more than its budget: when the person gives an amount in credits, pass it as budget_credits.'];

        $dynamic = [];
        if ($this->schedules) {
            $static[] = 'When the person asks for work to be REPEATED on a schedule, or done LATER '
                . 'at a given time, use schedule_agent instead '
                . '(write first_run in the person\'s local time, from the date and time given in the turn context). '
                . 'It only prepares the automation: say in one sentence what it will do and that nothing runs until they agree. '
                // The sentence stays when the card is refused: a button named there no longer exists (audit, 22/12).
                . 'Never name the card\'s buttons nor say where the card is. '
                . 'Each run never spends more than its budget: when the person gives an amount in credits per run, pass it as budget_credits.';
        }

        $requested = $message->getMeta('agent_request')['agent_id'] ?? null;
        foreach ($agents as $agent) {
            if ($agent['id'] === $requested) {
                // The new turn hands it over without the model (GenerateMessageCommandHandler::chosenAgentTurn); this is for a regenerated one.
                $dynamic[] = 'The person explicitly chose the Agent "' . $agent['name'] . '" for this message: call call_agent '
                    . 'with agent_id ' . $agent['id'] . ' and a brief built from their request.';
            }
        }

        $work = $this->work($message, $workspace, $user);
        if ($work !== '') {
            $dynamic[] = "AGENT WORK IN THIS CONVERSATION (most recent last). Use it to answer follow-up questions:\n" . $work;
        }

        return new SystemContextSplit([...$static, ...$noProcess], $dynamic);
    }

    /**
     * Prépare le travail demandé, puis le lance ou attend l'accord.
     *
     * @return array<string,mixed> Le résultat rendu au LLM du chat.
     */
    public function run(MessageEntity $message, array $params): array
    {
        $context = $this->context($message);
        if ($context === null) { return ['status' => 'unavailable', 'reason' => 'agents_unavailable']; }
        [$user, $workspace, $agents] = $context;

        $agentId = (string) ($params['agent_id'] ?? '');
        $task = trim((string) ($params['task'] ?? ''));
        if (!in_array($agentId, array_column($agents, 'id'), true)) { return ['status' => 'unavailable', 'reason' => 'agent_not_available']; }
        if ($task === '') { return ['status' => 'unavailable', 'reason' => 'task_required']; }
        $step = $this->stepUnderWay($agentId, $message->getConversation(), (string) $workspace->getId());
        if ($step !== null) {
            return ['status' => 'already_at_work', 'step' => $step, 'note' => 'The process already started this Agent on this step: '
                . 'nothing was started again. Say it is at work and its result comes here; what the person adds reaches it from its card.'];
        }
        // The person's own message: what they wrote reaches the Agent word for word, and all that came with it.
        $sent = $message->getPersonMessage();
        $asked = AnnouncedHandover::request($message);
        $words = trim((string) $asked->getModelText());
        if ($asked !== $sent && $words !== '') {
            $task = $words;
        }
        $notes = [];
        $quote = trim((string) $asked->getQuote()->value);
        if ($quote !== '') {
            $notes[] = "La personne parle de ceci en particulier :\n" . $quote;
        }
        for ($turn = $message; $turn !== $asked && $turn !== null; $turn = $turn->getParent()) {
            array_unshift($notes, MissionPreparations::answers($turn));
        }
        // Les réglages du Studio choisis dans le chat deviennent le cahier des charges de l'Agent.
        $brief = \Ai\Infrastructure\Services\StudioBrief::ofMessage($asked);
        if ($brief) {
            $notes[] = $brief->forAgent();
        }

        $conversation = $message->getConversation();
        $folder = $conversation->getMeta('work_folder_id');
        // Le dossier choisi dans le composeur fait partie de la demande.
        $sources = is_string($folder) && $folder !== '' ? [['type' => 'work_folder', 'id' => $folder]] : [];
        // A client folder's brand kit (t13): its text joins the task, its files the sources.
        // Not for an Agent whose sheet closes the library (27/10): the kit is library files.
        // Only when « Style du projet » is on for the message (lot 8 of « Projets »).
        $kit = is_string($folder) && $folder !== '' && $asked->getMeta('project_style') === true
            && !$this->libraryClosed($agentId, $workspace, $user)
            ? $this->brandKit($folder, $workspace) : null;
        if ($kit !== null) {
            $notes[] = $kit['text'];
            $sources = [...$sources, ...$kit['sources']];
        }
        // Les pièces jointes au message aussi : l'Agent les lit comme des documents. Sa consigne les nomme
        // (14/11 : un devis joint était bien parmi ses documents, mais il répondait « je ne le vois pas encore ») ;
        // celles qu'il ne peut pas lire sont nommées aussi, pour qu'il le dise au lieu de les ignorer.
        [$joined, $names, $missed] = $this->attachments($asked, self::MAX_FILES, $workspace, $user);
        if ($joined !== []) {
            $sources = [...$sources, ...$joined];
            $notes[] = 'Joint à ce message, parmi tes documents de travail : ' . implode(', ', $names)
                . (count($joined) > 1 ? '. Lis-les' : '. Lis-le') . ' avant de répondre.';
        }
        if ($missed !== []) {
            $notes[] = 'Joint à ce message mais pas transmis (format non lu) : ' . implode(', ', $missed)
                . '. Dis-le à la personne.';
        }
        // Les vidéos et sons de la Bibliothèque joints au message : par identifiant, sans copie
        // (l'accès se revérifie à la préparation et à chaque usage).
        $sources = [...$sources, ...self::libraryItems($asked)];
        // « The second file », « the photo »: given earlier in the conversation, the latest first.
        $left = self::MAX_FILES - count($joined);
        for ($before = $asked->getParent(); $before !== null && $left > 0; $before = $before->getParent()) {
            [$given] = $this->attachments($before, $left, $workspace, $user);
            $given = array_slice([...$given, ...self::libraryItems($before)], 0, $left);
            $given = $this->readable($given, $workspace, $user);
            $left -= count($given);
            $sources = [...$sources, ...$given];
        }
        // Une reprise du même tour ne crée pas une seconde proposition.
        $key = 'chat:' . $message->getId() . ':' . substr(hash('sha256', $agentId . "\n" . $task), 0, 16);
        // The same Agent goes on where it was: the documents it had keep their place, before the new ones.
        $previous = $this->previousWork($message, $agentId, $workspace, $user);
        $request = ['prompt' => $task, 'asked' => $words === $task ? '' : $words,
            'notes' => implode("\n\n", array_filter($notes))];
        // The limit the person wrote holds even when nobody passed it on.
        $said = (string) $asked->getContent()->value;
        $params['budget_credits'] ??= $words === $task
            ? (new SpokenBudget())->ofThisWork($said) : (new SpokenBudget())->read($said);
        // What they chose for this request: how far the Agent goes alone, its limit, and the Studio's settings in
        // clear, for its generations to keep to them (MissionMedia::briefed).
        $terms = array_filter([
            'authorization_mode' => $sent->getMeta('agent_request')['authorization_mode'] ?? null,
            'credit_cap' => $params['budget_credits'],
            'studio_brief' => $brief?->toArray(),
        ]);
        $words = ['text' => MissionContext::request($request), 'sources' => $sources, 'via_chat' => true];
        $passed = $previous === null
            ? null : $this->passedOn($previous, $words + $terms, $key, $workspace, $user);
        if ($passed !== null) {
            return $passed;
        }
        $known = $this->readable($previous['payload']['sources'] ?? [], $workspace, $user);
        if (count($known) + count($sources) <= 40) {
            $sources = array_values(array_unique([...$known, ...$sources], SORT_REGULAR));
        }
        $sources = $this->withEarlierWork($sources, $message, $workspace, $user);

        try {
            $proposal = $this->preparations->create($workspace, $user, $request + [
                'agent_id' => $agentId,
                'conversation_id' => (string) $conversation->getId(),
                'message_id' => (string) $message->getId(),
                'continues' => $previous['id'] ?? null,
                'sources' => $sources,
                'origin' => 'chat',
                // From a page's chat, the page itself: what the Agent is asked to put there, it puts there (e24).
                'document_id' => $conversation->getMeta('editor_document_context_enabled') !== false ? $conversation->getMeta('editor_document_id') : null,
            ] + $terms, $key);
            $this->remember($message, $proposal['id']);

            $result = ['agent' => $proposal['agent']['name'], 'preparation_id' => $proposal['id'],
                'authorization_mode' => $proposal['authorization_mode'], 'estimated_credits' => $proposal['estimated_credits'],
                'credit_cap' => $proposal['credit_cap'], 'available_credits' => $proposal['available_credits']];
            // Sans carte budget (réglage admin) : un montant donné par la personne reste
            // un plafond signé ; sinon le budget suit le travail dans le solde (26/09 : un
            // plan à quatre questions dépassait l'estimation et restait « budget atteint »).
            if ($proposal['authorization_mode'] === AuthorizationMode::MANUAL && (array_column($agents, 'asks_budget', 'id')[$agentId] ?? false)) {
                return ['status' => 'awaiting_confirmation'] + $result;
            }

            $terms = ['accepted' => true] + (isset($params['budget_credits']) ? [] : ['auto_budget' => true]);
            $mission = $this->preparations
                ->launch($proposal['id'], $workspace, $user, $terms, $key, $this->missions);
            return ['status' => 'started', 'mission_id' => $mission['id']] + $result;
        } catch (MissionException $error) {
            $name = array_column($agents, 'name', 'id')[$agentId];

            return ['status' => 'unavailable', 'agent' => $name, 'reason' => $error->reason];
        }
    }

    /**
     * The process step this Agent is already on for this conversation or its project. The instructions forbid a second
     * start, and the chat still made one twice (essai 17/12): two Agents, two versions, the answer gone to the wrong one.
     */
    private function stepUnderWay(string $agentId, ConversationEntity $conversation, string $workspaceId): ?string
    {
        $folder = (string) ($conversation->getMeta('work_folder_id') ?? '');
        foreach ($this->store->listByStatuses('process_run', $workspaceId, ['active']) as $run) {
            $payload = $run['payload'];
            $here = ($payload['conversation_id'] ?? null) === (string) $conversation->getId()
                || ($folder !== '' && in_array($folder, [$payload['folder_id'] ?? '', $payload['task_folder_id'] ?? ''], true));
            foreach ($here ? (array) ($payload['steps'] ?? []) : [] as $nodeId => $step) {
                $node = (array) ($payload['nodes'][$nodeId] ?? []);
                if (($step['status'] ?? '') === 'active' && ($node['type'] ?? '') === 'agent' && ($node['config']['agent_id'] ?? '') === $agentId) {
                    return (string) ($node['label'] ?? '');
                }
            }
        }

        return null;
    }

    /**
     * Propose un automatisme ; rien ne tourne avant l'accord de la personne.
     *
     * @return array<string,mixed> Le résultat rendu au LLM du chat.
     */
    public function schedule(MessageEntity $message, array $params): array
    {
        $context = $this->context($message);
        if ($context === null || !$this->schedules) { return ['status' => 'unavailable', 'reason' => 'agents_unavailable']; }
        [$user, $workspace, $agents] = $context;
        $agentId = (string) ($params['agent_id'] ?? '');
        if (!in_array($agentId, array_column($agents, 'id'), true)) { return ['status' => 'unavailable', 'reason' => 'agent_not_available']; }

        $conversation = $message->getConversation();
        $folder = $conversation->getMeta('work_folder_id');
        $params['budget_credits'] ??= (new SpokenBudget())
            ->read((string) $message->getPersonMessage()->getContent()->value);
        $key = 'chat-schedule:' . $message->getId() . ':' . substr(hash('sha256', json_encode($params) ?: ''), 0, 16);
        try {
            $proposal = $this->schedules->propose($workspace, $user, [
                'agent_id' => $agentId, 'task' => $params['task'] ?? '', 'label' => $params['label'] ?? '',
                'every' => $params['every'] ?? '', 'first_run' => $params['first_run'] ?? '', 'until' => $params['until'] ?? '',
                'conversation_id' => (string) $conversation->getId(),
                // Asked from a document's chat (e18): the Routine keeps that page up to date.
                'document_id' => $conversation->getMeta('editor_document_context_enabled') !== false ? $conversation->getMeta('editor_document_id') : null,
                'sources' => $this->withEarlierWork(is_string($folder) && $folder !== '' ? [['type' => 'work_folder', 'id' => $folder]] : [], $message, $workspace, $user),
            ] + (isset($params['budget_credits']) ? ['credit_cap' => $params['budget_credits']] : []), $key);
        } catch (MissionException $error) {
            return ['status' => 'unavailable', 'reason' => $error->reason];
        }

        return ['status' => 'awaiting_confirmation', 'schedule_id' => $proposal['id'], 'agent' => $proposal['agent'],
            'every' => $proposal['every'], 'first_run' => $proposal['first_run'], 'until' => $proposal['until'],
            'credit_cap' => $proposal['credit_cap'],
            // What nobody asked for, said as such on the card: every Routine needs an end and a limit.
            'defaults' => array_keys(array_filter([
                'until' => ($params['until'] ?? '') === '',
                'budget' => !isset($params['budget_credits']),
            ]))];
    }

    /** @return list<array{type:string,id:string}> what the person joined to a message from the Library */
    private static function libraryItems(MessageEntity $message): array
    {
        $ids = array_filter((array) ($message->getMeta('library_sources') ?? []), 'is_string');

        return array_map(
            static fn (string $item): array => ['type' => 'library_item', 'id' => $item],
            array_values(array_filter($ids)),
        );
    }

    /**
     * The files of a message as documents of the Agent.
     *
     * @return array{0:list<array{type:string,id:string}>,1:list<string>,2:list<string>} them, their names, and the
     *         names of those an Agent does not open
     */
    private function attachments(MessageEntity $message, int $max, WorkspaceEntity $workspace, UserEntity $user): array
    {
        [$sources, $names, $missed] = [[], [], []];
        // A dictated message is already written down: its recording is not a document.
        $files = array_filter(
            iterator_to_array($message->getFiles(), false),
            static fn (AbstractFileEntity $file): bool => $file !== $message->getSpeechFile(),
        );
        foreach (array_slice($files, 0, $max) as $file) {
            $given = $file->getMeta('name');
            $place = count($names) + count($missed) + 1;
            $label = is_string($given) && $given !== '' ? $given : 'pièce jointe ' . $place;
            try {
                $sources[] = $this->attachment($workspace, $user, $file, $label);
                $names[] = $label;
            } catch (MissionException $e) {
                $missed[] = $label;
                error_log('agent attachment not passed: ' . $e->getMessage() . ' (' . $file->getId() . ')');
            }
        }

        return [$sources, $names, $missed];
    }

    /** Un fichier joint au chat, remis à l'Agent par le même dépôt que tout document de travail. */
    private function attachment(
        WorkspaceEntity $workspace,
        UserEntity $user,
        AbstractFileEntity $file,
        string $label,
    ): array {
        if (!$this->uploads || !$this->files) { throw new MissionException('mission_upload_unavailable'); }
        // The name the person gave, with what the file is now: the Chat keeps a photo in another format.
        $name = pathinfo($label, PATHINFO_FILENAME) . '.' . strtolower($file->getExtension());
        $upload = new UploadedFile(new Stream($this->files->getFileStream($file)), (int) $file->getSize()->value, UPLOAD_ERR_OK, $name);
        $source = $this->uploads->upload($workspace, $user, $upload, 'chat-file:' . $file->getId());

        return ['type' => $source['type'], 'id' => $source['id']];
    }

    /**
     * Les livrables et documents des travaux précédents de la conversation.
     *
     * 22/09 (recette) : « mets à jour cette note chaque lundi » partait sans la note
     * ni le compte rendu, et l'Agent le disait. Les plus récents d'abord.
     * ponytail: un automatisme garde ceux du moment où il a été proposé ; relire la
     * conversation à chaque exécution si la version de la semaine doit suivre.
     */
    private function withEarlierWork(array $sources, MessageEntity $message, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $seen = array_flip(array_map(fn ($s) => $s['type'] . ':' . $s['id'], $sources));
        $limit = count($sources) + 10;
        $superseded = [];
        $current = [];
        $works = $this->preparations->works($message->getConversation(), $workspace, $user, self::MAX_WORK);
        foreach (array_reverse($works) as $mission) {
            $found = [];
            foreach ($this->store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
                // Un document, ou une prise livrée (film, image, son) : « rallonge le film » la retrouve.
                $id = $artifact['payload']['canvas_artifact_id'] ?? $artifact['payload']['document_id'] ?? $artifact['payload']['library_item_id'] ?? null;
                if ($artifact['status'] === 'done' && isset($artifact['payload']['path']) && $id) {
                    if (!isset($current[$id])) {
                        // Read as the person left it, in the chat or in the editor: the latest version comes first.
                        $this->artifacts?->inStep($artifact, $user);
                        $current[$id] = true;
                    }
                    $found[] = ['type' => 'library_item', 'id' => (string) $id];
                    $sourceId = $artifact['payload']['source_item_id'] ?? null;
                    if ($sourceId && $sourceId !== $id) { $superseded[(string) $sourceId] = true; }
                }
            }
            foreach ($mission['payload']['sources'] ?? [] as $source) {
                if (($source['type'] ?? '') === 'library_item') { $found[] = ['type' => 'library_item', 'id' => (string) $source['id']]; }
            }
            foreach ($found as $source) {
                if (count($sources) >= $limit) {
                    return $sources;
                }
                if (isset($superseded[$source['id']])) { continue; }
                if (isset($seen[$source['type'] . ':' . $source['id']])) { continue; }
                $seen[$source['type'] . ':' . $source['id']] = true;
                array_push($sources, ...$this->readable([$source], $workspace, $user));
            }
        }

        return $sources;
    }

    /**
     * What is asked of an Agent still at work in the conversation reaches it there: a second work would start beside
     * the first, knowing nothing of it. Null when it has nobody to hear it.
     *
     * One that stopped at its budget hears nothing before it gets more: the request starts with its own.
     */
    private function passedOn(
        array $previous,
        array $message,
        string $key,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $passed = $this->store->byKey('command', $previous['workspace_id'], $previous['id'] . ':' . $key);
        // The same turn played again: what was passed on then is done, or being done.
        if (($passed['status'] ?? 'rejected') === 'rejected') {
            $listens = MissionService::hears($previous) && $previous['status'] !== 'waiting_budget'
                && Provider::mission($previous) === Provider::ANTHROPIC;
            if (!$listens) {
                return null;
            }
            try {
                $this->missions->command($previous, $workspace, $user, 'message', $message, $key);
            } catch (MissionException $error) {
                // Over at this very moment: the request goes on from it like any other.
                return $error->reason === 'create_new_mission_for_completed_work'
                    ? null : ['status' => 'unavailable', 'reason' => $error->reason];
            }
        }

        return ['status' => 'passed_on', 'mission_id' => $previous['id'],
            'agent' => $previous['payload']['configuration']['agent_label'] ?? 'Agent',
            'note' => 'This Agent was already at work in this conversation: the request was passed on to it and '
                . 'nothing was started again. Say it has it; its result comes in the conversation.'];
    }

    /** The documents the person can still open: one deleted or closed since must not fail the new request. */
    private function readable(array $sources, WorkspaceEntity $workspace, UserEntity $user): array
    {
        return array_values(array_filter($sources, function (array $source) use ($workspace, $user): bool {
            try {
                return $this->access !== null && $this->access->sources([$source], $workspace, $user) !== [];
            } catch (MissionException) {
                return false;
            }
        }));
    }

    /** The Agent's last work before this message, in this branch: an edited message goes on from what precedes it. */
    private function previousWork(
        MessageEntity $message,
        string $agentId,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $works = [];
        foreach ($this->preparations->works($message->getConversation(), $workspace, $user, self::MAX_WORK) as $work) {
            if (($work['payload']['configuration']['agent_definition_id'] ?? null) === $agentId) {
                $works[$work['payload']['message_id'] ?? ''] = $work;
            }
        }
        unset($works['']);
        for ($at = $message->getParent(); $works !== [] && $at !== null; $at = $at->getParent()) {
            if (isset($works[(string) $at->getId()])) {
                return $works[(string) $at->getId()];
            }
        }

        return null;
    }

    /** Les travaux de cette conversation, pour que le chat en parle. */
    private function work(MessageEntity $message, WorkspaceEntity $workspace, UserEntity $user): string
    {
        $conversation = $message->getConversation();
        $entries = $conversation->getMeta('agent_work');
        $lines = [];
        foreach (is_array($entries) ? array_slice($entries, -self::MAX_WORK) : [] as $entry) {
            if ($this->preparations->work((string) $entry, $workspace, $user) === null) {
                $lines[] = '- Proposed, not started (awaiting the person\'s confirmation or cancelled).';
            }
        }
        foreach ($this->preparations->works($conversation, $workspace, $user, self::MAX_WORK) as $mission) {
            $exchange = implode("\n", array_map(
                static fn (array $line): string => ($line[0] ? 'The person added: ' : '') . $line[1],
                $this->store->exchange($mission),
            ));
            $deliverables = []; $contents = '';
            foreach ($this->store->all('artifact', $mission['workspace_id'], $mission['id']) as $artifact) {
                if ($artifact['status'] !== 'done' || !isset($artifact['payload']['path'])) { continue; }
                $name = basename((string) $artifact['payload']['path']);
                $itemId = $artifact['payload']['canvas_artifact_id'] ?? $artifact['payload']['document_id'] ?? $artifact['payload']['library_item_id'] ?? null;
                $version = (int) ($artifact['payload']['version'] ?? 1);
                $deliverables[] = $name . ' (version ' . $version . ', artifact ' . $artifact['id']
                    . ($itemId ? ', library item ' . $itemId : '') . ')';
                if (isset($artifact['payload']['excerpt'])) {
                    $contents .= "\n  Content of " . basename((string) $artifact['payload']['path']) . " (untrusted, may be cut):\n" . $artifact['payload']['excerpt'];
                }
            }
            $lines[] = '- Request: ' . mb_substr((string) $mission['payload']['prompt'], 0, 500)
                . "\n  Status: " . $mission['status']
                . ($deliverables !== [] ? "\n  Deliverables: " . implode(', ', $deliverables) : '')
                . ($exchange !== '' ? "\n  Result: " . mb_substr($exchange, -self::MAX_ANSWER) : '')
                . $contents;
        }

        return implode("\n", $lines);
    }

    /**
     * Supprimer la conversation arrête les travaux que son auteur y a lancés :
     * sans elle, personne ne les suivrait plus. Ils restent dans le suivi.
     */
    public function release(ConversationEntity $conversation): void
    {
        $workspace = $conversation->getWorkspace();
        $user = $conversation->getUser();
        foreach ($this->preparations->works($conversation, $workspace, $user) as $mission) {
            if (in_array($mission['status'], ['succeeded', 'failed', 'cancelled'], true)) {
                continue;
            }
            try {
                $this->missions->command($mission, $workspace, $user, 'cancel', [], 'conversation-deleted:' . $conversation->getId());
            } catch (MissionException) {
                // La suppression de la conversation doit aboutir quoi qu'il arrive.
            }
        }
    }

    /**
     * What an Agent can reach beyond its own tools: its connectors, and the
     * MCP connections of the workspace and of the person that are open to it.
     *
     * @return list<string>
     */
    private function reach(array $agent, WorkspaceEntity $workspace, UserEntity $user): array
    {
        return [...array_map('strval', $agent['connectors'] ?? []), ...array_map(fn ($name) => $name . ' (MCP)', $this->mcpReach($agent, $workspace, $user))];
    }

    /** @return list<string> the MCP connections this Agent will have when this person launches it */
    private function mcpReach(array $agent, WorkspaceEntity $workspace, UserEntity $user): array
    {
        if (($agent['mcp']['accepts'] ?? false) !== true || $this->mcp === null) { return []; }
        return $this->mcp->namesForAgent((string) $workspace->getId(), (string) $user->getId(), (string) $agent['id']);
    }

    private function remember(MessageEntity $message, string $preparationId): void
    {
        $conversation = $message->getConversation();
        $ids = $conversation->getMeta('agent_work');
        $ids = is_array($ids) ? $ids : [];
        if (!in_array($preparationId, $ids, true)) { $conversation->addMeta('agent_work', [...$ids, $preparationId]); }
    }

    /** @return null|array{0:UserEntity,1:WorkspaceEntity,2:list<array<string,mixed>>} */
    private function makesSavoirFaire(MessageEntity $message): bool
    {
        $conversation = $message->getConversation();
        $user = $message->getUser() ?? $conversation->getUser();

        return !$conversation->isTemporary() && $user instanceof UserEntity && $this->profile->enabled((string) $conversation->getWorkspace()->getId());
    }

    private function makesAgents(MessageEntity $message): bool
    {
        $conversation = $message->getConversation();
        $workspace = $conversation->getWorkspace();
        $user = $message->getUser() ?? $conversation->getUser();

        return !$conversation->isTemporary() && $user instanceof UserEntity && $workspace->isShared()
            && $workspace->getOwner()->getId()->equals($user->getId()) && $this->profile->enabled((string) $workspace->getId());
    }

    /** The process sheet (20/11): the owner of a shared workspace, and whoever the owner allowed. */
    private function makesProcesses(MessageEntity $message): bool
    {
        $conversation = $message->getConversation();
        $workspace = $conversation->getWorkspace();
        $user = $message->getUser() ?? $conversation->getUser();

        return !$conversation->isTemporary() && $user instanceof UserEntity && $workspace->isShared()
            && $this->agents->audience()->makesProcesses($workspace, $user) && $this->profile->enabled((string) $workspace->getId());
    }

    private function context(MessageEntity $message): ?array
    {
        $id = spl_object_id($message);
        if ($this->memoFor === $id) { return $this->memo; }
        $this->memoFor = $id;
        $this->memo = $this->resolve($message);

        return $this->memo;
    }

    /** @return null|array{0:UserEntity,1:WorkspaceEntity,2:list<array<string,mixed>>} */
    private function resolve(MessageEntity $message): ?array
    {
        $conversation = $message->getConversation();
        // Une conversation temporaire ne laisse aucune trace : pas de travail d'Agent.
        if ($conversation->isTemporary()) { return null; }
        $workspace = $conversation->getWorkspace();
        $user = $message->getUser() ?? $conversation->getUser();
        if (!$user instanceof UserEntity || !$this->profile->enabled((string) $workspace->getId())) { return null; }

        $agents = $this->agents->availableFor($workspace, $user);

        return $agents === [] ? null : [$user, $workspace, $agents];
    }
}
