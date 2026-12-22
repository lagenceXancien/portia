<?php

declare(strict_types=1);

namespace AgentWork\Application;
use Microsoft\Application\Graph\GraphClientException;
use AgentWork\Infrastructure\Persistence\MissionStore;

use AgentWork\Domain\MissionException;
use Ai\Application\Services\Tools\ToolExecutionContext;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Infrastructure\Services\CostCalculator;
use Composio\Application\ComposioUsageRecorder;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Tools\ComposioTool;
use Composio\Infrastructure\Tools\ComposioToolProvider;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;
use Composio\Application\ComposioActionKind;
use Composio\Application\ComposioToolkits;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Application\Services\WorkFolderContextRetrievalService;

/** Registry entries are published by an operator; user arguments never select PHP classes. */
final class MissionTools implements MissionToolRegistryInterface
{
    public function __construct(private MissionAccess $access, private ConnectionGrants $connections,
        private WorkFolderContextRetrievalService $folders, private ComposioCatalog $catalog,
        private CostCalculator $calculator, private ComposioUsageRecorder $usage,
        private ComposioToolkits $toolkits, private ComposioActionKind $kind,
        private \AgentWork\Infrastructure\Persistence\MissionStore $records,
        private \Shared\Infrastructure\Documents\Templates\OutputTemplateRenderService $renderer,
        private MissionArtifacts $artifacts, private MissionKnowledge $knowledge, private MissionSharePoint $sharepoint,
        private \File\Infrastructure\FileService $files, private MissionExcerpts $excerpts, private ?MissionMedia $media = null,
        private ?\Ai\Infrastructure\Services\Tools\EditorDocumentEdit $pageEdit = null,
        private ?\Ai\Infrastructure\Services\Tools\EditorDocumentContext $pageContext = null,
        private ?\Ai\Domain\Repositories\LibraryItemRepositoryInterface $libraryItems = null,
        private ?MissionTracking $tracking = null,
        private ?MissionGestures $gestures = null,
        private ?\Presentation\Services\PortiaApi $portia = null,
        private ?MissionFiles $fileBridge = null) {}

    public function definitions(array $mission): array
    {
        $result = [];
        $names = [...$mission['payload']['configuration']['tools'], self::DELIVERABLE, self::REPORT_FAILURE];
        if (($mission['payload']['gives'] ?? []) !== []) { $names = [...$names, self::RESULTS]; }
        if (self::canAsk($mission)) { $names = [...$names, self::ELICITATION]; }
        if ($this->pagesAvailable($mission)) { $names = [...$names, self::PAGE_READ, self::PAGE_WRITE]; }
        $types = array_column($mission['payload']['sources'] ?? $mission['payload']['configuration']['sources'] ?? [], 'type');
        $names = [...$names, ...$this->trackingNames($types)];
        // The door to the whole of Portia (lot 1, 15/11): find, then read, as the person who launched the work.
        if ($this->portia !== null) { $names = [...$names, self::FIND, self::READ, self::WRITE, self::CONFIRM]; }
        // Files between Portia and the applications (verrou 7, 08/12): a link out, a file kept from a link.
        if ($this->fileBridge !== null) { $names = [...$names, self::FILE_LINK, self::FILE_KEEP]; }
        // The gestures the Agent's sheet ticks, on the work's folder (lot 1, 14/11).
        if ($this->gestures !== null) { $names = [...$names, ...MissionGestures::names($mission, $types)]; }
        // What the admin closed on the Agent's sheet is not offered at all (trou n°10).
        $names = array_filter($names, fn (string $name): bool => $this->isOpen($mission, $name));
        foreach ($names as $name) {
            // « Remplir un dossier client » is gone with the client folders (lot 1 of « Projets », 18/11):
            // an Agent saved with it simply no longer has it.
            if (($mission['payload']['configuration']['profile']['tools'][$name]['handler'] ?? '') === 'work_system') { continue; }
            $tool = $this->definition($mission, $name);
            // Une action sans la source qu'elle exige ne sert qu'à échouer : pas de
            // livrable depuis un modèle sans preset.
            if (($tool['handler'] ?? '') === 'render_template' && !in_array('preset', $types, true)) { continue; }
            // La lecture ouvre un document ou une pièce de base ; un dossier seul se
            // refusait à chaque essai, et l'agent réessayait (17/09).
            if (($tool['handler'] ?? '') === 'source' && array_intersect($types, ['library_item', 'data_unit']) === []) { continue; }
            $result[] = ['name' => $name, 'description' => $tool['description'], 'inputSchema' => $tool['parameters']];
        }
        return $result;
    }
    /** Poser une question à la personne plutôt que deviner. */
    public const ELICITATION = 'ask_user';

    /**
     * The « Tracking » of the work's folder (trou n°10): open, late and this week's tasks, credits against budgets,
     * workload, every folder below it that the person who signed can read. Given whenever the work has a folder.
     */
    public const TRACKING = 'folder_tracking';
    public const TRACKING_LABEL = 'Lire le suivi du dossier';

    /**
     * La porte Portia (lot 1, 15/11, Yves: « ces agents doivent se comporter exactement comme Claude Code »):
     * instead of one coded action per need, the Agent finds what Portia can do in its own API inventory and
     * reads any of it, with the rights of the person who launched the work, as if they had clicked.
     */
    public const FIND = 'find_in_portia';
    public const READ = 'read_in_portia';
    /** Lot 2 (15/11): a change, following the work's mode; or one that always waits for the person's approval. */
    public const WRITE = 'write_in_portia';
    public const CONFIRM = 'write_with_approval_in_portia';
    public const DOOR_LABELS = [self::FIND => 'Chercher dans Portia', self::READ => 'Lire dans Portia',
        self::WRITE => 'Modifier dans Portia', self::CONFIRM => 'Modifier dans Portia, avec votre accord'];

    /**
     * What a change through the door is (Yves, 15/11): « closed » never, even with an approval (workspaces with
     * their members and invitations, the Agents and their rights, connectors, public pages, purges);
     * « sensitive » always asked (delete, share, move, publish, send, trash); the rest follows the mode.
     */
    public static function writeRule(string $method, string $path): string
    {
        if (!\Presentation\Services\PortiaApi::allowed($path) || !in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || str_ends_with($path, '/permanent')) { return 'closed'; }
        foreach (['/api/workspaces', '/api/missions', '/api/connectors', '/api/public', '/api/agent-builder'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) { return 'closed'; }
        }
        if ($method === 'DELETE' || str_starts_with($path, '/api/access/')
            || preg_match('#/(publish|send|share|share-options|publication|transfer|trash|move)(/|$)#', $path) === 1) { return 'sensitive'; }
        return 'normal';
    }

    /** Why this change may not go through this tool, or null. */
    private function writeRefusal(array $mission, string $name, array $arguments): ?string
    {
        $method = strtoupper((string) ($arguments['method'] ?? ''));
        $path = (string) ($arguments['path'] ?? '');
        $rule = self::writeRule($method, $path);
        if ($rule === 'closed') {
            return 'Cette modification ne passe jamais par un Agent (espace, membres, Agents et droits, connecteurs, purge), ou l\'adresse n\'est pas une adresse de Portia. Ne cherche pas d\'autre chemin : dis à la personne de le faire elle-même.';
        }
        $access = new PortiaAccess(configuration: $mission['payload']['configuration'] ?? []);
        $level = ($domain = self::domainOf($path)) === null ? PortiaAccess::WRITE
            : ($access->toArray()[$domain] ?? PortiaAccess::WRITE);
        if ($level === PortiaAccess::NONE || $level === PortiaAccess::READ) {
            return self::closedReason($access, $domain)
                ?? 'La fiche de cet Agent ne lui permet pas de modifier cette partie de Portia. '
                . 'Dis-le au lieu de chercher un autre chemin.';
        }
        if ($name === self::WRITE && ($rule === 'sensitive' || $level === PortiaAccess::ASK)) {
            return 'Cette modification demande toujours l\'accord de la personne : refais-la avec ' . self::CONFIRM . ', mêmes arguments.';
        }
        // A routine or a process step waits for a person's approval (verrou 1, 07/12); only the admin's test has no one to ask.
        if ($name === self::CONFIRM && ($mission['payload']['created_by_trigger'] ?? 'manual') === 'agent_test') {
            return 'Cette modification demande l\'accord d\'une personne, et personne n\'est là pour le donner. Ne réessaie pas ; dis dans ton compte rendu ce que tu aurais modifié.';
        }
        return null;
    }

    /** Which Portia access domain of the Agent's sheet an address of the API falls in; null for the rest. */
    public static function domainOf(string $path): ?string
    {
        foreach ([
            'folders' => ['/api/work-folders', '/api/work-folder-tasks', '/api/processes'],
            // Written documents are documents, though their address sits under the library (15/11).
            'documents' => ['/api/library/documents', '/api/editor', '/api/sources', '/api/sharepoint-sources', '/api/rag'],
            'library' => ['/api/library', '/api/presets', '/api/styles', '/api/assistants', '/api/promptkit'],
            'media' => ['/api/visual-studio', '/api/voices'],
        ] as $domain => $prefixes) {
            foreach ($prefixes as $prefix) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) { return $domain; }
            }
        }
        return null;
    }

    /** @return array<string,mixed> */
    private static function doorTool(string $name): array
    {
        if ($name === self::WRITE || $name === self::CONFIRM) {
            return ['handler' => 'portia', 'read_only' => false, 'credits' => 0, 'label' => self::DOOR_LABELS[$name]]
                + ($name === self::CONFIRM ? ['asks' => true] : [])
                + ['description' => ($name === self::WRITE
                    ? 'Crée ou modifie quelque chose dans Portia (POST, PUT, PATCH) à une adresse trouvée par find_in_portia (cherche « create », « update »…), avec les droits de la personne qui a lancé ce travail : une note, une tâche, un document… '
                    : 'Même chose que write_in_portia, pour ce qui demande toujours l\'accord de la personne : supprimer (DELETE), partager, déplacer, publier, envoyer, mettre à la corbeille, ou une partie de Portia que la fiche règle « avec accord ». ')
                    . 'body = exactement les champs que donne fields dans find_in_portia (un autre nom est ignoré) ; en cas d\'erreur, la réponse dit lesquels. Ne dis jamais qu\'une modification est faite avant que sa réponse le confirme (statut 2xx).',
                'parameters' => ['type' => 'object', 'required' => ['what', 'method', 'path'], 'additionalProperties' => false, 'properties' => [
                    // Like the description Claude Code gives each command: the card the person approves reads it (lot 4, 15/11).
                    'what' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 140,
                        'description' => 'Ce que fait cette modification, en une courte phrase pour la personne, dans sa langue, sans identifiant ni adresse (ex. : « Ajouter une note au projet Relances clients »).'],
                    'method' => ['type' => 'string', 'enum' => $name === self::WRITE ? ['POST', 'PUT', 'PATCH'] : ['POST', 'PUT', 'PATCH', 'DELETE']],
                    'path' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 300, 'description' => 'Une adresse sous /api/, accolades remplacées.'],
                    'body' => ['type' => 'object', 'description' => 'Les champs envoyés.'],
                ]]];
        }
        return $name === self::FIND ? [
            'handler' => 'portia', 'read_only' => true, 'preauthorized' => true, 'credits' => 0, 'label' => self::DOOR_LABELS[$name],
            'description' => 'Trouve ce que Portia sait faire sur un sujet : les adresses de son API (GET pour lire, POST, PUT, PATCH, '
                . 'DELETE pour modifier) dont le chemin ou le nom contient tous les mots donnés (en anglais : "folder items", "tasks", '
                . '"documents", "create task"…). Une adresse avec {accolades} attend un identifiant trouvé par une autre. '
                . 'Pour une modification, fields donne les champs attendus et leurs règles (required = obligatoire, in: = valeurs permises). '
                . 'Puis read_in_portia, write_in_portia ou write_with_approval_in_portia.',
            'parameters' => ['type' => 'object', 'required' => ['query'], 'additionalProperties' => false,
                'properties' => ['query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]]],
        ] : [
            'handler' => 'portia', 'read_only' => true, 'preauthorized' => true, 'credits' => 0, 'label' => self::DOOR_LABELS[$name],
            'description' => 'Lit une adresse de Portia trouvée par find_in_portia (GET), avec les droits de la personne qui a lancé '
                . 'ce travail : dossiers, tâches, notes, documents, processus, réunions… Remplace les {accolades} par de '
                . 'vrais identifiants. Lecture seule. Un refus (403, 404) se dit, il ne se contourne pas.',
            'parameters' => ['type' => 'object', 'required' => ['path'], 'additionalProperties' => false, 'properties' => [
                'path' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 300, 'description' => 'Une adresse sous /api/.'],
                'query' => ['type' => 'object', 'description' => 'Paramètres de la requête (limit, query, sort…).'],
            ]],
        ];
    }

    /** Accents as letters, not é: the Agent copied the escapes into what the person read (15/11). */
    private static function plain(string $json): string
    {
        $data = json_decode($json);
        return $data === null ? $json : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** An answer as this Agent may read it. */
    private static function readable(PortiaAccess $access, string $json): string
    {
        return self::plain($access->closes('documents')
            ? (string) json_encode(self::withoutDocuments(json_decode($json)), JSON_INVALID_UTF8_SUBSTITUTE)
            : $json);
    }

    /** The search and the library answer with whole documents whatever their address: only their title shows. */
    private static function withoutDocuments(mixed $data): mixed
    {
        if (is_object($data) && ($data->object ?? null) === 'document') {
            return [
                'object' => 'document',
                'id' => $data->id ?? null,
                'title' => $data->title ?? null,
                'closed' => true,
            ];
        }
        if (!is_object($data) && !is_array($data)) {
            return $data;
        }
        foreach ($data as &$value) {
            $value = self::withoutDocuments($value);
        }
        return $data;
    }

    /** Why the documents are closed when it is the model, not the sheet: the person must know what to change. */
    private static function closedReason(PortiaAccess $access, ?string $domain): ?string
    {
        return $domain === 'documents' && $access->modelRefused
            ? 'Le modèle de cet Agent n\'est pas autorisé à lire les documents internes : '
                . 'seul un administrateur peut l\'autoriser. '
                . 'Dis-le à la personne au lieu de chercher un autre chemin. '
                . 'Tu peux lire ce qu\'elle joint elle-même à sa demande.'
            : null;
    }

    /** @return array{output:string,credits:float} */
    private function door(array $mission, string $name, array $arguments, \Workspace\Domain\Entities\WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user): array
    {
        $levels = new PortiaAccess(configuration: $mission['payload']['configuration'] ?? []);
        if ($name === self::FIND) {
            // What the Agent's sheet closed is not even shown.
            $found = array_values(array_filter($this->portia->find((string) ($arguments['query'] ?? ''), ['get', 'post', 'put', 'patch', 'delete'], 60),
                static fn (array $found): bool => (($domain = self::domainOf($found['path'])) === null || !$levels->closes($domain))
                    && ($found['method'] === 'GET' || self::writeRule($found['method'], preg_replace('/\{[^}]+\}/', 'x', $found['path'])) !== 'closed')));
            return ['output' => json_encode(['found' => $found], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        $path = (string) ($arguments['path'] ?? '');
        if ($name === self::WRITE || $name === self::CONFIRM) {
            // Checked again at the last moment: the sheet or the rules may have changed while it waited.
            if (($refusal = $this->writeRefusal($mission, $name, $arguments)) !== null) { throw new MissionException('portia_write_refused', 403, $refusal); }
            $answer = $this->portia->call(strtoupper((string) $arguments['method']), $path, [], \Presentation\Services\PortiaApi::as($user, $workspace),
                is_array($arguments['body'] ?? null) ? $arguments['body'] : [], [\Presentation\Services\PortiaApi::AGENT => (string) $mission['id']]);
            // The route's own answer, success or refusal: the Agent reads which fields were wrong and corrects.
            return ['output' => json_encode([
                'status' => $answer['status'],
                'ok' => $answer['status'] < 300,
                'answer' => mb_substr(self::readable($levels, (string) $answer['body']), 0, 20000),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        if (!\Presentation\Services\PortiaApi::allowed($path)) {
            throw new MissionException('portia_address_refused', 422, 'path doit être une adresse sous /api/ donnée par find_in_portia, accolades remplacées.');
        }
        if (($domain = self::domainOf($path)) !== null && $levels->closes($domain)) {
            throw new MissionException('tool_not_allowed', 403, self::closedReason($levels, $domain)
                ?? 'La fiche de cet Agent ferme cette partie de Portia. Dis-le au lieu de chercher un autre chemin.');
        }
        // A folder's context quotes its documents.
        if ($levels->closes('documents') && preg_match('#^/api/work-folders/[^/]+/context/?$#', $path) === 1) {
            throw new MissionException('tool_not_allowed', 403, self::closedReason($levels, 'documents')
                ?? 'La fiche de cet Agent ferme les documents. Dis-le au lieu de chercher un autre chemin.');
        }
        $query = is_array($arguments['query'] ?? null) ? $arguments['query'] : [];
        $answer = $this->portia->get($path, $query, \Presentation\Services\PortiaApi::as($user, $workspace));
        if ($answer['body'] === null) {
            throw new MissionException('portia_read_failed', 422, 'Rien de lisible à cette adresse (statut ' . $answer['status'] . '). Vérifie l\'adresse et les identifiants avec find_in_portia ; un 403 est un refus, il se dit.');
        }
        // A shared work sees no more than its least-allowed member: the same answer for each of them, or nothing.
        foreach ($mission['payload']['collaborators'] ?? [] as $id) {
            if ($id === $mission['owner_id']) { continue; }
            $member = $this->access->user($id);
            $theirs = $member === null ? null : $this->portia->get($path, $query, \Presentation\Services\PortiaApi::as($member, $workspace));
            if (($theirs['body'] ?? null) !== $answer['body']) {
                throw new MissionException('portia_read_not_shared', 403, 'Ce travail est partagé et cette donnée n\'est pas visible de la même façon par chacun : elle reste fermée. Dis-le.');
            }
        }
        $body = self::readable($levels, $answer['body']);
        // ponytail: a long answer is cut, not paged; the Agent narrows it with query (limit, filters).
        return ['output' => strlen($body) > 60000 ? substr($body, 0, 60000) . "\n[coupé : resserre la demande avec query]" : $body, 'credits' => 0.0];
    }

    /**
     * The documents of the work's folder (15/11 real trial: an Agent launched on a folder could not open them,
     * read_selected_document only reads documents joined one by one). Given whenever the work has a folder.
     * Read straight from the folder, not from its shared context index: that index leaves out every document
     * kept in the folder (it only holds linked objects), and each one read here passes the person's own access.
     */
    public const FOLDER_DOCUMENTS = 'folder_documents';
    public const FOLDER_DOCUMENTS_LABEL = 'Lire les documents du dossier';

    /**
     * Files between Portia and the applications an Agent works with (verrou 7, 08/12), for any of them: a link of
     * an hour to a document, for whatever takes an address; a file at an address kept in the work's folder. A
     * Composio action's own file field takes { portia_document_id } and Portia sends the file (MissionFiles).
     */
    public const FILE_LINK = 'portia_file_link';
    public const FILE_KEEP = 'keep_file_from_link';
    public const FILE_LABELS = [self::FILE_LINK => 'Donner un lien vers un fichier', self::FILE_KEEP => 'Ranger un fichier depuis un lien'];

    private static function fileTool(string $name): array
    {
        return $name === self::FILE_LINK ? [
            'handler' => 'files', 'read_only' => true, 'preauthorized' => true, 'credits' => 0, 'label' => self::FILE_LABELS[$name],
            'description' => 'Rend un lien https valable une heure vers le fichier d\'un document de Portia (id donné par la liste des '
                . 'documents du dossier, ou par un livrable), pour un outil qui prend une adresse de fichier. Pour un champ fichier '
                . 'd\'une action Composio, mets plutôt {"portia_document_id": "<id>"} dans ce champ : Portia envoie le fichier lui-même.',
            'parameters' => ['type' => 'object', 'properties' => ['document_id' => ['type' => 'string']],
                'required' => ['document_id'], 'additionalProperties' => false],
        ] : [
            'handler' => 'files', 'read_only' => false, 'preauthorized' => true, 'credits' => 0, 'label' => self::FILE_LABELS[$name],
            'description' => 'Télécharge le fichier à une adresse https donnée par un outil (pièce jointe, export, lien de téléchargement) '
                . 'et le range dans le dossier de ce travail, comme un livrable. 50 Mo au plus. Rend l\'id du document créé.',
            'parameters' => ['type' => 'object', 'properties' => [
                'url' => ['type' => 'string'], 'filename' => ['type' => 'string', 'maxLength' => 150],
            ], 'required' => ['url', 'filename'], 'additionalProperties' => false],
        ];
    }

    /** @param list<string> $types the work's source types @return list<string> */
    private function trackingNames(array $types): array
    {
        if (!in_array('work_folder', $types, true)) {
            return [];
        }

        return [...($this->tracking !== null ? [self::TRACKING] : []), self::FOLDER_DOCUMENTS];
    }

    /**
     * The documents of a folder and its subfolders, most recent first, each with the folder it is in; whoever
     * reads them checks each one against the reader (the Agents here, the Chat in WorkFolderContext).
     *
     * @return list<array{0:\Ai\Domain\Entities\AbstractLibraryItemEntity,1:WorkFolderEntity}>
     */
    public static function documentsIn(\Ai\Domain\Repositories\LibraryItemRepositoryInterface $library, \Workspace\Domain\Entities\WorkspaceEntity $workspace, WorkFolderEntity $folder): array
    {
        // The folder and its subfolders (recette 08/12): a process files the brief in « 1. Brief », and the Agent
        // on the project said there was none. ponytail: 30 folders, the 20 most recent documents, 20,000 characters
        // each; a search when folders hold more.
        $folders = [$folder];
        for ($i = 0; $i < count($folders) && count($folders) < 30; $i++) {
            foreach ($folders[$i]->getChildren() as $child) {
                // What was set aside there is no longer the project's word (essai 17/12).
                if ($child->getName() !== ProjectDocuments::ARCHIVES) { $folders[] = $child; }
            }
        }
        $items = [];
        foreach (array_slice($folders, 0, 30) as $each) {
            foreach ($library->filterByWorkspace($workspace)
                ->filterByMetaValue('work_folder_id', (string) $each->getId())
                ->excludeMetaKey('work_folder_task_id')
                ->filterByType(\Ai\Domain\ValueObjects\ItemType::DOCUMENT)
                ->setMaxResults(new \Shared\Domain\ValueObjects\MaxResults(20)) as $item) {
                $items[] = [$item, $each];
            }
        }
        usort($items, static fn (array $a, array $b): int => ($b[0]->getUpdatedAt() ?? $b[0]->getCreatedAt()) <=> ($a[0]->getUpdatedAt() ?? $a[0]->getCreatedAt()));

        return array_slice($items, 0, 20);
    }

    /** @return array{output:string,credits:float} */
    private function readFolderDocuments(array $mission, \Workspace\Domain\Entities\WorkspaceEntity $workspace, \User\Domain\Entities\UserEntity $user): array
    {
        $index = array_search('work_folder', array_column($mission['payload']['sources'], 'type'), true);
        $folder = $index === false ? null : ($this->access->sources([$mission['payload']['sources'][$index]], $workspace, $user)[0] ?? null);
        if (!$folder instanceof WorkFolderEntity || $this->libraryItems === null) { throw new MissionException('selected_source_required', 422); }
        $documents = [];
        $fresh = $this->records->get($mission['id']);
        $sources = [];
        foreach ($fresh['payload']['sources'] as $source) { $sources[MissionStore::fingerprint($source)] = $source; }
        foreach (self::documentsIn($this->libraryItems, $workspace, $folder) as [$item, $in]) {
            $source = ['type' => 'library_item', 'id' => (string) $item->getId()];
            // Each one as the person who launched the work may read it; one they may not is left out.
            try { $entity = $this->access->sources([$source], $workspace, $user)[0]; } catch (MissionException) { continue; }
            if (!$entity instanceof DocumentEntity) { continue; }
            try { $text = $this->excerpts->plainText($entity, 20000); } catch (MissionException) { $text = mb_substr((string) $entity->getContent()->value, 0, 20000); }
            $documents[] = ['id' => (string) $entity->getId(), 'title' => (string) $entity->getTitle()->value, 'updated_at' => ($entity->getUpdatedAt() ?? $entity->getCreatedAt())?->format('Y-m-d'),
                'folder' => $in->getName(), 'text' => $text];
            $sources[MissionStore::fingerprint($source)] = $source;
        }
        $fresh['payload']['sources'] = array_values($sources);
        // A shared work sees no more than its least-allowed member.
        $this->access->audience($fresh);
        $this->records->save($fresh, 'mission.sources_expanded');

        return ['output' => json_encode(['folder' => $folder->getName(), 'documents' => $documents], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /** @return array<string,mixed> */
    private static function folderDocuments(): array
    {
        return [
            'handler' => 'folder_documents', 'read_only' => true, 'preauthorized' => true, 'credits' => 0,
            'label' => self::FOLDER_DOCUMENTS_LABEL,
            'description' => 'Rend le titre, le dossier et le texte des documents rangés dans le dossier de ce travail et ses sous-dossiers, que la personne '
                . 'peut lire. Appelle-le avant de dire qu’un document manque.',
            'parameters' => [
                'type' => 'object',
                'properties' => ['reason' => ['type' => 'string', 'maxLength' => 200]],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * La page qu'une Routine tient à jour (e18) : la lire, puis y écrire bloc par bloc,
     * avec les droits de la personne qui a signé la Routine.
     */
    public const PAGE_READ = 'read_page';
    public const PAGE_WRITE = 'write_page';
    /** How the page tools read in the work's steps, not « Claude · read_page » (02/10). */
    public const PAGE_LABELS = [self::PAGE_READ => 'Lire la page', self::PAGE_WRITE => 'Écrire dans la page'];

    /** La page cible du travail, ou null. */
    public static function pageOf(array $mission): ?string
    {
        $id = $mission['payload']['document_id'] ?? null;
        return is_string($id) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $id) ? $id : null;
    }

    private function pagesAvailable(array $mission): bool
    {
        return self::pageOf($mission) !== null && $this->pageEdit && $this->pageContext && $this->libraryItems;
    }

    /** The Routine that keeps the page up to date, or null for a work asked from the page's chat (e24). */
    public static function routineOf(array $mission): ?string
    {
        $label = trim((string) ($mission['payload']['routine_label'] ?? ''));
        return $label !== '' ? $label : null;
    }

    /** @return array<string,mixed> */
    private function pageTool(string $name, bool $routine): array
    {
        if ($name === self::PAGE_READ) {
            return [
                'handler' => 'page', 'read_only' => true, 'preauthorized' => true, 'credits' => 0,
                'label' => self::PAGE_LABELS[self::PAGE_READ],
                'description' => ($routine ? 'Lit la page que ce travail tient à jour' : 'Lit la page d’où la personne a demandé ce travail')
                    . ', bloc par bloc, avec l’identifiant et le Markdown de chacun, et ses consignes. À appeler avant write_page.',
                'parameters' => ['type' => 'object', 'properties' => ['reason' => ['type' => 'string', 'maxLength' => 200]], 'additionalProperties' => false],
            ];
        }
        $schema = $this->pageEdit->getDefinitions();
        return [
            'handler' => 'page', 'read_only' => false, 'preauthorized' => true, 'credits' => 0,
            'label' => self::PAGE_LABELS[self::PAGE_WRITE],
            'description' => $routine
                ? 'Écrit dans la page que ce travail tient à jour, bloc par bloc, en désignant les blocs par les identifiants de read_page : '
                    . 'ajoute la nouvelle section (datée) là où elle va, sans remplacer ce qui est déjà écrit ni les consignes et actions de la page. '
                    . 'S’il n’y a rien de nouveau à signaler, n’écris rien.'
                : 'Écrit dans la page d’où la personne a demandé ce travail, bloc par bloc, en désignant les blocs par les identifiants de read_page : '
                    . 'pose ce que la demande dit d’y mettre (un film, une image, un son par son take_id dans media ; un texte), là où elle le dit, '
                    . 'sans remplacer ce qui est déjà écrit ni les consignes et actions de la page. C’est la seule façon de mettre quelque chose dans la page.',
            'parameters' => $schema + ['additionalProperties' => false],
        ];
    }

    /**
     * Déposer un livrable dans Avatawork, tout de suite.
     *
     * Le fournisseur ne publie /workspace/outputs qu'à la clôture du tour, et
     * le 22/09 son bac à sable hébergé n'en clôturait aucun : le rapport écrit
     * était perdu. Déposé par cette action, le livrable ne dépend plus de lui.
     */
    public const DELIVERABLE = 'deposit_deliverable';

    /**
     * An operation as a person reads it (08/12, shared by the approval tasks and the « done for you » card): what
     * the Agent said it does, else the action's label (« Outlook · Create draft »), else its name made readable;
     * never « composio__outlook_create_draft ».
     */
    public static function operationLabel(array $operation, array $mission = []): string
    {
        $name = (string) ($operation['payload']['name'] ?? '');
        $what = trim((string) ($operation['payload']['arguments']['what'] ?? ''));
        if ($what !== '') {
            return mb_substr($what, 0, 140);
        }
        $action = $operation['payload']['arguments']['action'] ?? null;
        $label = in_array($name, [AgentConnectors::READ, AgentConnectors::ACT], true) && is_string($action) && $action !== ''
            ? ucfirst(strtolower((string) ($operation['payload']['arguments']['app'] ?? ''))) . ' · ' . strtoupper($action)
            : (string) ($operation['payload']['label']
                ?? $mission['payload']['configuration']['profile']['tools'][$name]['label']
                ?? self::label($name) ?? '');
        if ($label === '' && preg_match('/^composio_+([a-z0-9]+)_+(.+)$/i', $name, $match) === 1) {
            $label = ucfirst(strtolower($match[1])) . ' · ' . strtoupper($match[2]);
        }
        if ($label === '') {
            $label = ucfirst(trim(str_replace('_', ' ', $name)));
        }
        if (preg_match('/^(.+) · ([A-Z0-9_]+)$/u', $label, $match) === 1) {
            $words = explode(' ', strtolower(str_replace('_', ' ', $match[2])));
            if (count($words) > 1 && $words[0] === strtolower(explode(' ', $match[1])[0])) {
                array_shift($words);
            }
            $label = $match[1] . ' · ' . ucfirst(implode(' ', $words));
        }

        return mb_substr($label, 0, 140);
    }

    /** A built-in action in the person's words (« Déposer le livrable »), null for any other. */
    public static function label(string $name): ?string
    {
        return match ($name) {
            self::DELIVERABLE => self::deliverable()['label'],
            self::REPORT_FAILURE => self::REPORT_FAILURE_LABEL,
            self::RESULTS => self::RESULTS_LABEL,
            self::ELICITATION => self::elicitation()['label'],
            self::PAGE_READ, self::PAGE_WRITE => self::PAGE_LABELS[$name],
            self::TRACKING => self::TRACKING_LABEL,
            self::FOLDER_DOCUMENTS => self::FOLDER_DOCUMENTS_LABEL,
            self::FILE_LINK, self::FILE_KEEP => self::FILE_LABELS[$name],
            self::FIND, self::READ, self::WRITE, self::CONFIRM => self::DOOR_LABELS[$name],
            AgentConnectors::FIND, AgentConnectors::READ, AgentConnectors::ACT => AgentConnectors::LABELS[$name],
            default => MissionGestures::LABELS[$name] ?? null,
        };
    }

    /**
     * Claude's web search hands its sources back wrapped in citation tags, which the Agent copied into its
     * report (t08, 29/09: 55 « (cite index="7-3">…</cite> » in one market study). The quoted text stays.
     */
    public static function withoutCitationMarkup(string $content): string
    {
        return (string) preg_replace(['/[(<]cite(?:\s+index="[^"]*")?>/u', '/<\/cite>/u'], '', $content);
    }
    private const DELIVERABLE_TYPES = ['md', 'txt', 'html', 'csv', 'json'];
    private const MAX_DELIVERABLE = 1048576;

    /** @return array<string,mixed> */
    public static function deliverable(): array
    {
        return [
            'handler' => 'deliverable', 'read_only' => false, 'preauthorized' => true, 'credits' => 0,
            'label' => 'Déposer un livrable',
            'description' => 'Remet un livrable terminé (rapport, synthèse, fiche, tableau…) à la personne, dans sa bibliothèque. '
                . 'C\'est le seul moyen de lui livrer un fichier : un fichier écrit ailleurs ne lui parvient pas. '
                . 'Formats texte : ' . implode(', ', self::DELIVERABLE_TYPES) . ' (Markdown de préférence). '
                . 'Appelle-la une fois par livrable, avec le contenu complet, avant ta réponse finale. '
                // Essai 15/12: a quote redone became « devis-v2-16M.md » next to « devis.md ».
                . 'Une nouvelle version d\'un livrable déjà remis (une révision, un chiffrage refait) garde exactement le même nom de fichier, sans « -v2 » : '
                . 'le document est mis à jour et sa version d\'avant reste dans son historique. '
                // The chat turns a file name into a tag that opens it; a tool name means nothing to the person.
                . 'Dans ta réponse, désigne le livrable par son nom de fichier exact, sans jamais nommer cette action ni aucun outil. '
                . 'Pour une image, une vidéo, une voix off ou une musique produite dans ce travail, donne son take_id au lieu du contenu.',
            'parameters' => ['type' => 'object', 'properties' => [
                'filename' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Nom du fichier avec son extension, ex. rapport-tendances-ia.md'],
                'content' => ['type' => 'string', 'description' => 'Contenu complet du livrable.'],
                'folder' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Le sous-dossier du projet où le ranger, par son nom (ex. « 3. Budget »), quand la consigne en nomme un. Ne le déplace pas ensuite.'],
                'take_id' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Une image, une vidéo, une voix ou une musique terminée de ce travail, à remettre telle quelle.'],
            ], 'required' => ['filename'], 'additionalProperties' => false],
        ];
    }
    /**
     * What a process step expects back (verrou 2, 07/12): the Agent hands each result by its name, and the blocks
     * after it read them as answers given on the way ({Statut}, « Si : {Montant} > 10 000 »).
     */
    public const RESULTS = 'give_results';
    public const RESULTS_LABEL = 'Rendre les résultats';

    /** @param list<array{label:string,type:string,options?:list<string>}> $gives */
    public static function results(array $gives): array
    {
        $lines = array_map(static fn (array $one): string => '- ' . $one['label'] . ' : ' . self::expects($one), $gives);

        return [
            'handler' => 'results', 'read_only' => true, 'preauthorized' => true, 'credits' => 0,
            'label' => self::RESULTS_LABEL,
            'description' => 'Rend au processus les résultats que la suite attend. Appelle-la une fois, quand ton travail est fini, '
                . 'avant ta réponse finale ; rappelle-la pour corriger une valeur. Résultats attendus :' . "\n" . implode("\n", $lines),
            'parameters' => ['type' => 'object', 'properties' => [
                'results' => ['type' => 'array', 'maxItems' => 12, 'items' => ['type' => 'object', 'properties' => [
                    'name' => ['type' => 'string', 'enum' => array_column($gives, 'label')],
                    'value' => ['type' => 'string', 'maxLength' => 500],
                ], 'required' => ['name', 'value'], 'additionalProperties' => false]],
            ], 'required' => ['results'], 'additionalProperties' => false],
        ];
    }

    /**
     * The results as the process keeps them, each checked against what it expects; a wrong one comes back to the
     * Agent, which corrects it.
     *
     * @return array<string,string> name => value
     */
    public static function handedOn(array $gives, array $arguments): array
    {
        $kept = [];
        foreach ((array) ($arguments['results'] ?? []) as $result) {
            $name = (string) ($result['name'] ?? '');
            $value = trim((string) ($result['value'] ?? ''));
            $expected = array_values(array_filter($gives, static fn (array $one): bool => $one['label'] === $name))[0] ?? null;
            if ($expected === null) { throw new MissionException('unknown_result', 422, '« ' . $name . ' » n\'est pas un résultat attendu.'); }
            $value = $expected['type'] === 'yesno' ? (['oui' => 'yes', 'non' => 'no'][mb_strtolower($value)] ?? mb_strtolower($value)) : $value;
            $wrong = match ($expected['type']) {
                'yesno' => !in_array($value, ['yes', 'no'], true),
                'choice' => !in_array($value, (array) ($expected['options'] ?? []), true),
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1,
                default => $value === '',
            };
            if ($wrong) { throw new MissionException('invalid_result', 422, '« ' . $name . ' » attend ' . self::expects($expected) . '.'); }
            $kept[$name] = $value;
        }

        return $kept;
    }

    private static function expects(array $one): string
    {
        return match ($one['type']) {
            'yesno' => 'yes ou no',
            'date' => 'une date AAAA-MM-JJ',
            'choice' => 'exactement l\'un de : ' . implode(' | ', (array) ($one['options'] ?? [])),
            default => 'un texte court',
        };
    }

    /** @return array<string,string> the results the Agent handed on, the last given for each name */
    public static function resultsOf(iterable $operations): array
    {
        $kept = [];
        $deposited = null;
        foreach ($operations as $operation) {
            if ($operation['status'] !== 'done') { continue; }
            $output = json_decode((string) ($operation['payload']['result']['output'] ?? ''), true);
            // The document the Agent deposited last (08/12), for a result that is a document.
            $deposited ??= is_string($output['document_id'] ?? null) ? $output['document_id'] : null;
            if (($operation['payload']['name'] ?? '') !== self::RESULTS) { continue; }
            // Newest first (the store's order): a value given again wins over the one before.
            $kept += (array) ($output['handed_on'] ?? []);
        }
        // « Devis (document) » (recette 08/12): the Agent wrote a sentence about the quote, and the attachment
        // that read it found no document. A document result is the document it deposited, when it gave no id.
        foreach ($kept as $label => $value) {
            if ($deposited !== null && preg_match('/\((document|fichier|file)\)\s*$/iu', (string) $label) === 1
                && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', trim((string) $value)) !== 1) {
                $kept[$label] = $deposited;
            }
        }

        return $kept;
    }

    /**
     * Explicit failure or blockage declared by an Agent (08/12): instead of ending with « succeeded » while
     * writing « I could not do it », the Agent signals failed or blocked with a human-readable reason.
     */
    public const REPORT_FAILURE = 'report_failure';
    public const REPORT_FAILURE_LABEL = 'Signaler un échec ou un blocage';

    /** @return array<string,mixed> */
    public static function reportFailure(): array
    {
        return [
            'handler' => 'report_failure', 'read_only' => true, 'preauthorized' => true, 'credits' => 0,
            'label' => self::REPORT_FAILURE_LABEL,
            'description' => 'Signale explicitement que tu ne peux pas accomplir ce travail : utilise « failed » si la tâche est impossible '
                . '(document ou donnée absente, accès refusé, consigne irréalisable) ou « blocked » si tu es bloqué faute d’un élément '
                . 'ou d’une action extérieure que tu ne peux pas obtenir par ask_user. Appelle-la dès que tu constates l’impossibilité, '
                . 'avec une raison claire pour la personne, au lieu de terminer normalement en écrivant que tu n’as pas pu.',
            'parameters' => ['type' => 'object', 'properties' => [
                'status' => ['type' => 'string', 'enum' => ['failed', 'blocked'], 'description' => 'failed (impossible à réaliser) ou blocked (bloqué en attente d’un élément manquant).'],
                'reason' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 1000, 'description' => 'Raison claire et lisible, dans la langue de la personne, expliquant ce qui empêche d’accomplir le travail.'],
            ], 'required' => ['status', 'reason'], 'additionalProperties' => false],
        ];
    }

    /** @return array{status:string,reason:string} */
    public static function validateFailureReport(array $arguments): array
    {
        $status = strtolower(trim((string) ($arguments['status'] ?? '')));
        $reason = trim((string) ($arguments['reason'] ?? ''));
        if (!in_array($status, ['failed', 'blocked'], true)) {
            throw new MissionException('invalid_failure_status', 422, 'status doit être « failed » ou « blocked ».');
        }
        if ($reason === '' || mb_strlen($reason) < 3) {
            throw new MissionException('invalid_failure_reason', 422, 'Indique une raison claire d’au moins 3 caractères.');
        }

        return ['status' => $status, 'reason' => mb_substr($reason, 0, 1000)];
    }

    /** @return ?array{status:string,reason:string} the latest explicit failure report for this attempt, if any */
    public static function reportedFailure(iterable $operations, ?string $attemptId = null): ?array
    {
        foreach ($operations as $operation) {
            if (($operation['status'] ?? '') !== 'done') { continue; }
            if (($operation['payload']['name'] ?? '') !== self::REPORT_FAILURE) { continue; }
            if (!empty($operation['payload']['superseded'])) { continue; }
            if ($attemptId !== null && ($operation['payload']['attempt_id'] ?? null) !== $attemptId) { continue; }
            $output = json_decode((string) ($operation['payload']['result']['output'] ?? ''), true);
            $status = (string) ($output['status'] ?? '');
            $reason = trim((string) ($output['reason'] ?? ''));
            if (in_array($status, ['failed', 'blocked'], true) && $reason !== '') {
                return ['status' => $status, 'reason' => mb_substr($reason, 0, 1000)];
            }
        }

        return null;
    }
    public const MAX_QUESTION = 300;
    public const MAX_OPTION = 80;
    public const MAX_OPTIONS = 6;
    /** Up to three questions in one call, answered from one card (recette 26/09: one by one cost a round trip each). */
    public const MAX_MORE_QUESTIONS = 2;
    public const MAX_PLAN_STEPS = 12;

    /**
     * Whether the Agent may stop and ask a person (17/11, like Claude Code).
     *
     * Work someone follows (chat, by hand) asks unless its mode is « Ignorer
     * les permissions ». A process step or a routine asks whatever its mode:
     * no one watches, but someone is told and answers later (the launcher in a
     * task, the routine's owner in its conversation). A question is not an
     * approval: approvals keep their own rules. A dry run and the admin's
     * automated test have no one to answer.
     */
    public static function canAsk(array $mission): bool
    {
        $trigger = $mission['payload']['created_by_trigger'] ?? 'manual';
        if ($trigger === 'agent_test' || ($mission['payload']['configuration']['dry_run'] ?? false) === true) { return false; }
        return !in_array($trigger, ['manual', 'chat'], true)
            || \AgentWork\Domain\AuthorizationMode::allowsElicitation(
                $mission['payload']['authorization_mode'] ?? \AgentWork\Domain\AuthorizationMode::DEFAULT
            );
    }

    /** @return array<string,mixed> */
    public static function elicitation(): array
    {
        return [
            'handler' => 'ask_user', 'elicitation' => true, 'read_only' => true, 'credits' => 0,
            'label' => 'Poser une question',
            'description' => 'Demander une précision à la personne au lieu de deviner. '
                . 'La question fait au plus ' . self::MAX_QUESTION . ' caractères, avec 2 à ' . self::MAX_OPTIONS
                . ' réponses possibles de ' . self::MAX_OPTION . ' caractères au plus. '
                . 'Pour poser plusieurs questions, pose-les toutes dans cet appel : la première dans question et options, '
                . 'jusqu\'à ' . self::MAX_MORE_QUESTIONS . ' autres dans more_questions ; la personne y répond en une fois. '
                . 'Écris la question et chaque réponse en français soigné, avec tous les accents (é, è, à, ç…) : elles s’affichent telles quelles. '
                . 'Avant de produire, joins ton plan dans plan (idée de Fal Agent, 29/09) : ses étapes, chacune avec le nom du modèle tel que la liste le donne (sans fournisseur), '
                . 'le nombre de générations et leur coût estimé en crédits ; la personne le voit en tableau avec son total au-dessus de tes questions. '
                . 'Ne jamais demander un mot de passe, un jeton, une clé ou un moyen de paiement.',
            'parameters' => ['type' => 'object', 'properties' => [
                'question' => ['type' => 'string', 'maxLength' => 2000],
                'options' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 500]],
                'multiple' => ['type' => 'boolean'],
                'more_questions' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'object', 'properties' => [
                    'question' => ['type' => 'string', 'maxLength' => 2000],
                    'options' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 500]],
                    'multiple' => ['type' => 'boolean'],
                ], 'required' => ['question', 'options'], 'additionalProperties' => false]],
                'plan' => ['type' => 'object', 'properties' => [
                    'steps' => ['type' => 'array', 'maxItems' => self::MAX_PLAN_STEPS, 'items' => ['type' => 'object', 'properties' => [
                        'title' => ['type' => 'string', 'maxLength' => 120],
                        'model' => ['type' => 'string', 'maxLength' => 80],
                        'count' => ['type' => 'integer', 'minimum' => 1],
                        'credits' => ['type' => 'number', 'minimum' => 0],
                    ], 'required' => ['title', 'credits'], 'additionalProperties' => false]],
                ], 'required' => ['steps'], 'additionalProperties' => false],
            ], 'required' => ['question', 'options'], 'additionalProperties' => false],
        ];
    }

    /**
     * Pourquoi cette question ne peut pas être posée, ou null.
     *
     * Les bornes sont vérifiées ici plutôt que dans le schéma : un refus
     * revient au modèle comme résultat d'outil et il reformule, là où une
     * erreur de schéma arrêterait la demande et attendrait un opérateur.
     */
    public static function elicitationRefusal(array $arguments): ?string
    {
        $more = $arguments['more_questions'] ?? [];
        if (!is_array($more) || count($more) > self::MAX_MORE_QUESTIONS) { return 'elicitation_too_many_questions'; }
        if (isset($arguments['plan'])) {
            $steps = $arguments['plan']['steps'] ?? null;
            if (!is_array($steps) || $steps === [] || count($steps) > self::MAX_PLAN_STEPS) { return 'elicitation_plan_invalid'; }
            foreach ($steps as $step) {
                $title = is_array($step) && is_string($step['title'] ?? null) ? trim($step['title']) : '';
                if ($title === '' || mb_strlen($title) > 120 || !is_numeric($step['credits'] ?? null) || $step['credits'] < 0
                    || (isset($step['model']) && (!is_string($step['model']) || mb_strlen($step['model']) > 80))
                    || (isset($step['count']) && (!is_int($step['count']) || $step['count'] < 1))) { return 'elicitation_plan_invalid'; }
            }
        }
        foreach ([$arguments, ...array_values($more)] as $asked) {
            if (!is_array($asked)) { return 'elicitation_question_invalid'; }
            $question = is_string($asked['question'] ?? null) ? trim($asked['question']) : '';
            $options = is_array($asked['options'] ?? null) ? array_values($asked['options']) : [];
            if ($question === '' || mb_strlen($question) > self::MAX_QUESTION) { return 'elicitation_question_invalid'; }
            if (count($options) < 2 || count($options) > self::MAX_OPTIONS) { return 'elicitation_options_invalid'; }
            foreach ($options as $option) {
                if (!is_string($option) || trim($option) === '' || mb_strlen($option) > self::MAX_OPTION) { return 'elicitation_options_invalid'; }
            }
            // Un secret ne se demande pas dans une conversation, et la bonne
            // volonté du modèle n'est pas une garantie.
            $haystack = $question . ' ' . implode(' ', $options);
            if (preg_match('/(mot de passe|password|passphrase|jeton|token|api[ _-]?key|cl[ée] (?:api|secr[èe]te|priv[ée]e)|secret|identifiants?|credentials?|carte bancaire|num[ée]ro de carte|iban|cvv|cvc)/iu', $haystack)) {
                return 'elicitation_secret_forbidden';
            }
        }
        return null;
    }

    /** An application's action, once the plan, the platform and the month's usage allow the application ; null asks only that. */
    private function composioAction(WorkspaceEntity $workspace, string $toolkit, ?string $slug): array
    {
        $plan = $workspace->getSubscription()?->getPlan()->getConfig();
        if (($plan?->tools['composio'] ?? false) !== true || !$this->toolkits->isAvailable($toolkit) || !$this->usage->allows($workspace)) { throw new MissionException('composio_not_available', 403); }
        if ($slug === null) { return []; }
        foreach ($this->catalog->actions($toolkit) as $candidate) {
            if ($candidate['slug'] === $slug) {
                $readOnly = $this->kind->isReadOnly($candidate['slug'], $candidate['read_only']);
                if (!$readOnly && (($plan?->tools['composio_write'] ?? false) !== true || !$this->toolkits->allowsWriting($toolkit))) { throw new MissionException('composio_write_forbidden', 403); }
                return $candidate;
            }
        }
        throw new MissionException('composio_action_unavailable', 403, 'No such action: find it with ' . AgentConnectors::FIND . '.');
    }

    /** @return array{output:string} */
    private function callComposio(array $mission, WorkspaceEntity $workspace, \Composio\Domain\Entities\ComposioConnectionEntity $connection, string $key, array $action, bool $readOnly, array $arguments): array
    {
        $adapter = new ComposioTool($this->catalog, $this->calculator, $this->usage, $key, $action['slug'], $connection->getToolkit(),
            $action['description'], $action['parameters'], $connection->getConnectedAccountId(), $readOnly, $this->fileBridge);

        return ['output' => $adapter->callInContext(new ToolExecutionContext($workspace, $connection->getUser(), $mission['id']), $arguments)->content];
    }

    public function definition(array $mission, string $name): array
    {
        // Called anyway, a closed tool is refused (trou n°10).
        $this->assertOpen($mission, $name);
        if ($name === self::ELICITATION) {
            if (!self::canAsk($mission)) { throw new MissionException('tool_not_allowed', 403); }
            return self::elicitation();
        }
        if ($name === self::DELIVERABLE) { return self::deliverable(); }
        if ($name === self::REPORT_FAILURE) { return self::reportFailure(); }
        if ($name === self::RESULTS) {
            if (($mission['payload']['gives'] ?? []) === []) { throw new MissionException('tool_not_allowed', 403); }
            return self::results($mission['payload']['gives']);
        }
        if ($name === self::TRACKING && $this->tracking !== null) {
            return $this->tracking->tool();
        }
        if ($name === self::FOLDER_DOCUMENTS) {
            if (!in_array('work_folder', array_column($mission['payload']['sources'] ?? [], 'type'), true)) { throw new MissionException('tool_not_allowed', 403); }
            return self::folderDocuments();
        }
        if (in_array($name, [self::FIND, self::READ, self::WRITE, self::CONFIRM], true)) {
            if ($this->portia === null) { throw new MissionException('tool_not_allowed', 403); }
            return self::doorTool($name);
        }
        if ($name === self::FILE_LINK || $name === self::FILE_KEEP) {
            if ($this->fileBridge === null) { throw new MissionException('tool_not_allowed', 403); }
            return self::fileTool($name);
        }
        if (in_array($name, MissionGestures::ALL, true)) {
            $types = array_column($mission['payload']['sources'] ?? [], 'type');
            if ($this->gestures === null || !in_array($name, MissionGestures::names($mission, $types), true)) { throw new MissionException('tool_not_allowed', 403); }
            // Ticked « with my approval » (lot 4): the person approves each one first, whatever the mode.
            return MissionGestures::tool($name) + (in_array($name, (array) ($mission['payload']['configuration']['gestures_ask'] ?? []), true) ? ['asks' => true] : []);
        }
        if ($name === self::PAGE_READ || $name === self::PAGE_WRITE) {
            if (!$this->pagesAvailable($mission)) { throw new MissionException('tool_not_allowed', 403); }
            return $this->pageTool($name, self::routineOf($mission) !== null);
        }
        $config = $mission['payload']['configuration'];
        if (!in_array($name, $config['tools'], true)) { throw new MissionException('tool_not_allowed', 403); }
        $tool = $config['profile']['tools'][$name] ?? [];
        if (!in_array($tool['handler'] ?? '', ['source', 'folder_context', 'composio', 'app_find', 'app_action', 'render_template', 'knowledge', 'sharepoint_folder', 'sharepoint_upload', ...MissionMedia::HANDLERS], true)) { throw new MissionException('tool_handler_not_available', 422); }
        if (in_array($tool['handler'], MissionMedia::HANDLERS, true) && !$this->media) { throw new MissionException('tool_handler_not_available', 422); }
        if (!isset($tool['description'], $tool['parameters'], $tool['credits']) || !is_numeric($tool['credits']) || $tool['credits'] < 0) { throw new MissionException('tool_configuration_incomplete', 422); }
        if (in_array($tool['handler'], ['render_template', 'sharepoint_folder', 'sharepoint_upload'], true) && ($tool['read_only'] ?? false) === true) { throw new MissionException('invalid_write_tool_policy', 422); }
        return $tool;
    }
    /**
     * The page and its task, without the texts of the project's other documents.
     *
     * @param array<string,mixed> $read
     * @return array<string,mixed>
     */
    private static function pageOnly(array $read): array
    {
        unset($read['work_folder_context']);
        foreach (array_keys($read['work_folder_task']['attached_objects']['items'] ?? []) as $index) {
            unset($read['work_folder_task']['attached_objects']['items'][$index]['content_excerpt']);
        }

        return $read;
    }

    /** Whether the Agent's sheet, as copied onto this work, lets it use this tool (trou n°10). */
    private function isOpen(array $mission, string $name): bool
    {
        $configuration = $mission['payload']['configuration'];
        $published = $configuration['profile']['tools'][$name] ?? [];

        return (new PortiaAccess(configuration: $configuration))->allows($name, $published);
    }

    private function assertOpen(array $mission, string $name): void
    {
        if (!$this->isOpen($mission, $name)) {
            throw new MissionException('tool_not_allowed', 403);
        }
    }

    /** Ce que l'action coûtera : son tarif publié, ou celui de la génération demandée. */
    public function estimate(array $mission, string $name, array $arguments): float
    {
        $tool = $this->definition($mission, $name);
        return in_array($tool['handler'] ?? '', MissionMedia::HANDLERS, true) && $this->media
            ? $this->media->estimate($mission, $tool['handler'], $arguments)
            : (float) ($tool['credits'] ?? 0);
    }
    public function validate(array $mission, string $name, array $arguments): void
    {
        $tool = $this->definition($mission, $name);
        if (strlen(json_encode($arguments, JSON_THROW_ON_ERROR)) > 100000) { throw new MissionException('tool_arguments_too_large', 422); }
        // Refused before any approval card: the person is never asked for what cannot happen.
        if (($name === self::WRITE || $name === self::CONFIRM) && ($refusal = $this->writeRefusal($mission, $name, $arguments)) !== null) {
            throw new MissionException('portia_write_refused', 422, $refusal);
        }
        ToolArguments::validate($arguments, $tool['parameters']);
        foreach ($tool['parameters']['required'] ?? [] as $key) { if (!array_key_exists($key, $arguments)) { throw new MissionException('tool_argument_required:' . $key, 422); } }
        if (($tool['parameters']['additionalProperties'] ?? true) === false && array_diff(array_keys($arguments), array_keys($tool['parameters']['properties'] ?? []))) { throw new MissionException('unexpected_tool_argument', 422); }
    }
    public function execute(array $mission, string $name, array $arguments, string $operationId = ''): array
    {
        // La réponse vient de la personne, jamais d'ici : la passerelle met
        // l'appel en attente et le termine quand elle a répondu.
        if ($name === self::ELICITATION) { throw new MissionException('elicitation_answer_required'); }
        $this->access->audience($mission);
        [$workspace, $user] = $this->access->identities($mission);
        $tool = $this->definition($mission, $name);
        $this->validate($mission, $name, $arguments);
        if ($tool['handler'] === 'files') {
            if ($name === self::FILE_LINK) {
                return ['output' => json_encode($this->fileBridge->link((string) $arguments['document_id'], $workspace, $user), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'credits' => 0.0];
            }
            $file = $this->fileBridge->fetch((string) $arguments['url'], (string) $arguments['filename']);
            $kept = $this->artifacts->rendered($mission, 'link:' . hash('sha256', (string) $arguments['url']), $file['name'], $file['bytes']);
            return ['output' => json_encode(['kept' => $file['name'], 'document_id' => $kept['payload']['document_id'] ?? null], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        if ($tool['handler'] === 'results') {
            return ['output' => json_encode(['handed_on' => self::handedOn($mission['payload']['gives'], $arguments)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        if ($tool['handler'] === 'report_failure') {
            return ['output' => json_encode(self::validateFailureReport($arguments), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        if ($tool['handler'] === 'deliverable' && trim((string) ($arguments['take_id'] ?? '')) !== '') {
            if (!$this->media) { throw new MissionException('deliverable_take_unavailable', 422); }
            $artifact = $this->media->deposit($mission, trim((string) $arguments['take_id']), trim((string) $arguments['filename']));
            return ['output' => json_encode(['deposited' => $artifact['payload']['path'], 'take_id' => $artifact['payload']['library_item_id']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        if ($tool['handler'] === 'deliverable') {
            $filename = trim((string) $arguments['filename']);
            $content = self::withoutCitationMarkup((string) ($arguments['content'] ?? ''));
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            // Un refus revient à l'agent comme résultat : il corrige et redépose.
            if (!in_array($extension, self::DELIVERABLE_TYPES, true)) { throw new MissionException('deliverable_type_unsupported', 422, 'Formats acceptés : ' . implode(', ', self::DELIVERABLE_TYPES) . '.'); }
            if (trim($content) === '' || strlen($content) > self::MAX_DELIVERABLE) { throw new MissionException('deliverable_content_invalid', 422, 'Le contenu doit être non vide et faire au plus 1 Mo.'); }
            $subfolder = trim((string) ($arguments['folder'] ?? ''));
            $key = [$name, $filename, hash('sha256', $content), ...($subfolder !== '' ? [$subfolder] : [])];
            $artifact = $this->artifacts->rendered($mission, MissionStore::fingerprint($key), $filename, $content, $subfolder);
            // Le chat relit ce passage pour que la conversation continue sur le livrable lui-même.
            if (!isset($artifact['payload']['excerpt'])) { $artifact['payload']['excerpt'] = mb_substr($content, 0, 6000); $artifact = $this->records->save($artifact); }
            return ['output' => json_encode(['deposited' => $artifact['payload']['path'] ?? $filename, 'document_id' => $artifact['payload']['document_id'] ?? null], JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        if (in_array($tool['handler'], MissionMedia::HANDLERS, true)) {
            return $this->media->execute($mission, $tool['handler'], $arguments, $operationId);
        }
        if ($tool['handler'] === 'page') {
            // Relue à chaque appel avec les droits d'aujourd'hui de la personne qui a signé.
            try { $page = $this->libraryItems->ofId(new \Shared\Domain\ValueObjects\Id((string) self::pageOf($mission))); }
            catch (\Throwable) { throw new MissionException('page_not_found', 404, 'La page n’existe plus : dis-le sans rien écrire ailleurs.'); }
            if (!$page instanceof \Ai\Domain\Entities\DocumentEntity || $page->isTrashed() || !$page->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new MissionException('page_not_found', 404, 'La page n’existe plus : dis-le sans rien écrire ailleurs.');
            }
            if ($name === self::PAGE_READ) {
                $read = $this->pageContext->contextFor($page, $workspace, $user);
                $access = new PortiaAccess(configuration: $mission['payload']['configuration'] ?? []);
                if ($access->closes('documents')) {
                    $read = self::pageOnly($read);
                }
                $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
                return ['output' => json_encode($read, $flags), 'credits' => 0.0];
            }
            try {
                // Signed by the Routine, or as the Agent's writing when the page's chat asked for it.
                $result = $this->pageEdit->edit($page, $workspace, $user, $arguments, self::routineOf($mission));
            } catch (\Ai\Infrastructure\Services\Tools\CallException $error) {
                throw new MissionException('page_edit_refused', 422, $error->getMessage());
            }
            return ['output' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
        }
        if ($tool['handler'] === 'gesture') {
            return $this->gestures->run($mission, $name, $arguments, $workspace, $user);
        }
        if ($tool['handler'] === 'tracking') {
            return $this->tracking->run($mission, $workspace, $user);
        }
        if (in_array($tool['handler'], ['sharepoint_folder', 'sharepoint_upload'], true)) {
            $fileSource = $mission['payload']['sources'][$arguments['file_source_index'] ?? -1] ?? null;
            if ($tool['handler'] === 'sharepoint_upload' && is_array($fileSource) && (isset($fileSource['excerpt']) || isset($fileSource['excerpts']))) {
                throw new MissionException('excerpt_file_requires_materialization', 422);
            }
            try {
                $result = $this->sharepoint->execute($mission, $tool['handler'], $arguments, $operationId);
            } catch (GraphClientException $error) {
                // The creator's Microsoft consent expired (AX Brain and SharePoint, lot 6): the step says so.
                throw $this->sharepoint->reconnectRefusal($error) ?? $error;
            }
            return ['output' => json_encode($result, JSON_THROW_ON_ERROR), 'credits' => (float) $tool['credits']];
        }
        if ($tool['handler'] === 'composio') {
            $connection = $this->connections->resolve($mission, $name, $workspace);
            $action = $this->composioAction($workspace, $connection->getToolkit(), (string) ($tool['slug'] ?? ''));
            $readOnly = $this->kind->isReadOnly($action['slug'], $action['read_only']);
            if (!$readOnly && ($tool['read_only'] ?? false) === true) { throw new MissionException('tool_policy_changed'); }
            return $this->callComposio($mission, $workspace, $connection, $name, $action, $readOnly, $arguments) + ['credits' => (float) $tool['credits']];
        }
        // Any action of an application, found by search (08/12): the person's « never » holds, a change waits for their approval.
        if ($tool['handler'] === 'app_find' || $tool['handler'] === 'app_action') {
            $app = (string) ($arguments['app'] ?? '');
            if (!isset($tool['apps'][$app])) { throw new MissionException('composio_action_unavailable', 403); }
            $connection = $this->connections->resolve($mission, AgentConnectors::APP . $app, $workspace);
            if ($tool['handler'] === 'app_find') {
                $this->composioAction($workspace, $app, null);
                $actions = [];
                foreach ($this->catalog->actions($app) as $action) {
                    $readOnly = $this->kind->isReadOnly($action['slug'], $action['read_only']);
                    if ($connection->permission($action['slug'], $readOnly) === \Composio\Domain\Entities\ComposioConnectionEntity::NEVER) { continue; }
                    if (!$readOnly && ($tool['apps'][$app]['writes'] ?? false) !== true) { continue; }
                    $actions[] = ['read_only' => $readOnly] + $action;
                }
                $found = AgentConnectors::search($actions, (string) ($arguments['query'] ?? ''));
                return ['output' => json_encode($found === [] ? ['actions' => [], 'hint' => 'Nothing matches: try other English words.']
                    : ['actions' => $found, 'next' => 'Run one with ' . AgentConnectors::READ . ' when it only reads, else with ' . AgentConnectors::ACT . '.'], JSON_THROW_ON_ERROR), 'credits' => 0.0];
            }
            $action = $this->composioAction($workspace, $app, (string) ($arguments['action'] ?? ''));
            $readOnly = $this->kind->isReadOnly($action['slug'], $action['read_only']);
            $permission = $connection->permission($action['slug'], $readOnly);
            if ($permission === \Composio\Domain\Entities\ComposioConnectionEntity::NEVER) { throw new MissionException('composio_action_refused', 403, 'The person refused this action.'); }
            if (!$readOnly && ($tool['apps'][$app]['writes'] ?? false) !== true) { throw new MissionException('composio_write_forbidden', 403); }
            if (($tool['read_only'] ?? false) === true && (!$readOnly || $permission === \Composio\Domain\Entities\ComposioConnectionEntity::ASK)) {
                throw new MissionException('app_action_needs_approval', 422, 'This action changes something or needs the person\'s approval: run it with ' . AgentConnectors::ACT . '.');
            }
            return $this->callComposio($mission, $workspace, $connection, ComposioToolProvider::key($action['slug']), $action, $readOnly, (array) ($arguments['arguments'] ?? [])) + ['credits' => 0.0];
        }
        if ($name === self::FOLDER_DOCUMENTS) {
            return $this->readFolderDocuments($mission, $workspace, $user);
        }
        if (in_array($name, [self::FIND, self::READ, self::WRITE, self::CONFIRM], true)) {
            return $this->door($mission, $name, $arguments, $workspace, $user);
        }
        $index = filter_var($arguments['source_index'] ?? null, FILTER_VALIDATE_INT);
        if ($index === false || !isset($mission['payload']['sources'][$index])) { throw new MissionException('selected_source_required', 422); }
        $entity = $this->access->sources([$mission['payload']['sources'][$index]], $workspace, $user)[0];
        if ($tool['handler'] === 'knowledge' && $entity instanceof WorkFolderEntity) {
            if ($this->excerpts->hasSelections($mission)) {
                return ['output' => json_encode(['blocks' => $this->excerpts->selectedContext($mission), 'scope' => 'confirmed_excerpts_only'], JSON_THROW_ON_ERROR), 'credits' => (float) $tool['credits']];
            }
            return ['output' => json_encode($this->knowledge->search($mission, (string) ($arguments['query'] ?? ''), $entity->getId()), JSON_THROW_ON_ERROR), 'credits' => (float) $tool['credits']];
        }
        if ($tool['handler'] === 'render_template' && $entity instanceof \Preset\Domain\Entities\PresetEntity) {
            $template = null;
            foreach ($entity->getOutputTemplates() as $candidate) { if ((string) $candidate->getId() === ($arguments['template_id'] ?? '')) { $template = $candidate; break; } }
            $template ??= $entity->getDefaultOutputTemplate();
            if (!$template) { throw new MissionException('template_not_found', 422); }
            $rendered = $this->renderer->render($template, $arguments['data'] ?? [], (string) ($arguments['title'] ?? 'Livrable'));
            $artifact = $this->artifacts->rendered($mission, \AgentWork\Infrastructure\Persistence\MissionStore::fingerprint([$name, $arguments]), $rendered->getFilename(), $rendered->getContent());
            return ['output' => json_encode($artifact['payload'], JSON_THROW_ON_ERROR), 'credits' => (float) $tool['credits']];
        }
        if ($tool['handler'] === 'folder_context' && $entity instanceof WorkFolderEntity) {
            if ($this->excerpts->hasSelections($mission)) {
                return ['output' => json_encode($this->excerpts->selectedContext($mission), JSON_THROW_ON_ERROR), 'credits' => (float) $tool['credits']];
            }
            $r = $this->folders->retrieve($entity, (string) ($arguments['query'] ?? ''));
            // The folder index can contain linked objects and parent context. Track
            // their actual ACLs before allowing these passages into a shared session.
            $fresh = $this->records->get($mission['id']);
            $sources = $fresh['payload']['sources'];
            foreach ($r->blocks as $block) {
                $meta = $block['metadata'] ?? [];
                foreach (['folder_id', 'client_folder_id', 'linked_folder_id'] as $field) {
                    if (!empty($meta[$field])) { $sources[] = ['type' => 'work_folder', 'id' => $meta[$field]]; }
                }
                if (!empty($meta['document_id'])) { $sources[] = ['type' => 'library_item', 'id' => $meta['document_id']]; }
                if (!empty($meta['resource_id'])) {
                    $type = $meta['resource_type'] ?? $meta['link_type'] ?? '';
                    if ($type === 'conversation') { $type = 'library_item'; }
                    if (!in_array($type, ['library_item', 'assistant', 'preset'], true)) { throw new MissionException('linked_source_requires_access_adapter'); }
                    $sources[] = ['type' => $type, 'id' => $meta['resource_id']];
                }
            }
            $fresh['payload']['sources'] = array_values(array_reduce($sources, function ($carry, $source) { $carry[MissionStore::fingerprint($source)] = $source; return $carry; }, []));
            $this->access->audience($fresh);
            $this->records->save($fresh, 'mission.sources_expanded');
            return ['output' => json_encode($r->blocks, JSON_THROW_ON_ERROR), 'credits' => (float) $tool['credits'] + (float) $r->cost->value];
        }
        if ($entity instanceof DocumentEntity) {
            $selected = $this->excerpts->sourceContent($entity, $mission['payload']['sources'][$index]);
            if ($selected === null) {
                // Un fichier joint à la demande est un document dont le texte est
                // dans la pièce jointe : son contenu, lui, est vide. La lecture
                // renvoyait donc du vide, et l'agent travaillait à l'aveugle.
                try { $selected = $this->excerpts->plainText($entity, 60000); }
                catch (MissionException) { $selected = mb_substr((string) $entity->getContent()->value, 0, 60000); }
            }
            if (trim($selected) === '') { throw new MissionException('source_has_no_readable_text', 422); }
            return ['output' => $selected, 'credits' => (float) $tool['credits']];
        }
        // Une pièce de la base de connaissances d'un assistant se lit comme un
        // document : c'est un fichier, et le lecteur du produit sait l'ouvrir.
        if ($entity instanceof \Dataset\Domain\Entities\FileUnitEntity) {
            $selected = $this->excerpts->sourceContent($entity, $mission['payload']['sources'][$index]);
            return ['output' => $selected ?? $this->excerpts->plainText($entity, 60000), 'credits' => (float) $tool['credits']];
        }
        // Un lien n'est pas lu ici : aller le chercher serait une sortie réseau
        // que personne n'a autorisée pour cette mission.
        if ($entity instanceof \Dataset\Domain\Entities\LinkUnitEntity) {
            throw new MissionException('linked_source_requires_access_adapter', 422);
        }
        throw new MissionException('source_requires_specialized_reader', 422);
    }
    /** @return array{subject?: string} the title of the document an address of Portia names, when it names one */
    private function subject(string $path, string $workspaceId): array
    {
        preg_match_all('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i', $path, $ids);
        foreach ($this->libraryItems === null ? [] : $ids[0] as $id) {
            try {
                $item = $this->libraryItems->ofId(new Id($id));
            } catch (\Throwable) {
                continue;
            }
            $title = trim((string) $item->getTitle()->value);
            if ($title !== '' && (string) $item->getWorkspace()->getId() === $workspaceId) {
                return ['subject' => mb_substr($title, 0, 140)];
            }
        }

        return [];
    }

    public function approvalContext(array $mission, string $name, array $arguments): array
    {
        $tool = $this->definition($mission, $name); [$workspace, $user] = $this->access->identities($mission);
        $context = ['handler' => $tool['handler']];
        if ($tool['handler'] === 'composio') {
            $connection = $this->connections->resolve($mission, $name, $workspace);
            $context += ['connection_id' => (string) $connection->getId(), 'account_id' => $connection->getConnectedAccountId(),
                'account_label' => $connection->getToolkit() . ' — ' . $connection->getUser()->getEmail()->value,
                'owner_id' => (string) $connection->getUser()->getId(), 'action' => $tool['slug']];
        }
        if (str_starts_with($tool['handler'], 'sharepoint_')) { $context += $this->sharepoint->account($mission, $arguments); }
        foreach (['source_index', 'file_source_index'] as $key) {
            $source = $mission['payload']['sources'][$arguments[$key] ?? -1] ?? null;
            if (!$source) { continue; }
            $entity = $this->access->sources([$source], $workspace, $user)[0];
            // La personne autorise une écriture dans « Dossier Dupont », pas dans « source index 0 ».
            $label = match (true) {
                $entity instanceof WorkFolderEntity => $entity->getName(),
                $entity instanceof DocumentEntity => (string) $entity->getTitle()->value,
                $entity instanceof \Preset\Domain\Entities\PresetEntity => (string) $entity->getTitle()->value,
                default => null,
            };
            if ($label !== null && $label !== '') { $context[$key . '_label'] = $label; }
            $selected = $this->excerpts->sourceContent($entity, $source);
            if ($selected !== null) {
                $context[$key . '_sha256'] = hash('sha256', $selected);
                $context[$key . '_scope'] = 'confirmed_excerpts_only';
                continue;
            }
            $file = $entity instanceof \Dataset\Domain\Entities\FileUnitEntity ? $entity->getFile() : null;
            if ($entity instanceof \Preset\Domain\Entities\PresetEntity) {
                $template = $entity->getDefaultOutputTemplate();
                foreach ($entity->getOutputTemplates() as $candidate) { if ((string) $candidate->getId() === ($arguments['template_id'] ?? '')) { $template = $candidate; break; } }
                $file = $template?->getFile();
            }
            if ($file) {
                $context['file_name'] = basename($file->getObjectKey()->value);
                $stream = $this->files->getFileStream($file);
                try { $hash = hash_init('sha256'); hash_update_stream($hash, $stream); $context[$key . '_sha256'] = hash_final($hash); }
                finally { fclose($stream); }
            }
        }
        // An application's action found by search (08/12): the card says what it does, in the person's words.
        if ($tool['handler'] === 'app_action') {
            $context['what'] = mb_substr(trim((string) ($arguments['what'] ?? '')), 0, 140)
                ?: self::operationLabel(['payload' => ['name' => $name, 'arguments' => $arguments]]);
        }
        // The person approves « Create Work Folder Item » in Portia, not a bare address.
        if ($tool['handler'] === 'portia' && isset($arguments['method'], $arguments['path']) && $this->portia !== null) {
            $context += ['what' => mb_substr(trim((string) ($arguments['what'] ?? '')), 0, 140), 'method' => (string) $arguments['method'], 'path' => (string) $arguments['path'],
                'action' => $this->portia->describe((string) $arguments['method'], (string) $arguments['path'])];
            // Which document it bears on, by its title (essai 17/12: a move said where to, not what).
            $context += $this->subject((string) $arguments['path'], (string) $workspace->getId());
        }
        return $context;
    }
}
