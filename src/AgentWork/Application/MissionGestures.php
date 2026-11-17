<?php

declare(strict_types=1);

namespace AgentWork\Application;

use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use AgentWork\Domain\MissionException;
use DateTime;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\FolderStages;
use Presentation\Services\ProcessFolders;
use Presentation\Services\ProcessSteps;
use Presentation\Services\TaskNotices;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What an Agent does with the team in its work's folder (lot 1 of « Processus par consigne », 14/11): give a task,
 * ask for an approval, tell someone, set the folder's stage, open sub-folders. Each one is offered only when the
 * Agent's sheet ticks it (Yves 14/11: none by default) and the work has a folder. A task or an approval it gives
 * shows in « My tasks » and in the folder like a process's, marked with the work it comes from.
 */
final class MissionGestures
{
    public const GIVE = 'folder_give_task';
    public const APPROVAL = 'folder_request_approval';
    public const NOTIFY = 'folder_notify';
    public const STAGE = 'folder_set_stage';
    public const SUBFOLDERS = 'folder_create_subfolders';
    public const NAMES = [self::GIVE, self::APPROVAL, self::NOTIFY, self::STAGE, self::SUBFOLDERS];
    /** Waiting for what they give (lot 2): offered with them, never ticked on its own. */
    public const WAIT = 'folder_wait';
    /** Its plan and log, read in the folder (lot 3): offered with the gestures too. */
    public const PLAN = 'folder_plan';
    /** The mail a process's next approval shows, corrected and sent by whoever approves (lot 2, 15/11): process runs only. */
    public const MAIL = 'folder_prepare_mail';
    public const ALL = [...self::NAMES, self::WAIT, self::PLAN, self::MAIL];

    /** How each one reads in the work's steps. */
    public const LABELS = [
        self::GIVE => 'Confier une tâche', self::APPROVAL => 'Demander une validation', self::NOTIFY => 'Prévenir quelqu’un',
        self::STAGE => 'Poser le statut du dossier', self::SUBFOLDERS => 'Créer des sous-dossiers',
        self::WAIT => 'Attendre une réponse', self::PLAN => 'Tenir son plan à jour', self::MAIL => 'Préparer un mail',
    ];

    private const TO = [
        'type' => 'string', 'minLength' => 1, 'maxLength' => 160,
        'description' => 'À qui : le nom ou l’e-mail d’une personne de l’espace, ou le nom d’un poste (la liste des postes et de qui les tient est dans tes consignes).',
    ];
    private const DUE = ['type' => 'integer', 'minimum' => 0, 'maximum' => 365, 'description' => 'Délai en jours ; 0 ou absent : sans échéance.'];

    public function __construct(
        private MissionAccess $access,
        private TaskAssignee $assignees,
        private TaskNotices $notices,
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $documents,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $folderService,
        private ProcessFolders $folderWork,
        private FolderStages $stages,
        private ?AgentDefinitions $agents = null,
        private ?MissionSourceEvents $sourceEvents = null,
        private ?MissionWaits $waits = null,
        private ?MissionPlans $plans = null,
        private ?\AgentWork\Infrastructure\Persistence\MissionStore $store = null,
    ) {
    }

    /** @param list<string> $types the work's source types @return list<string> the gestures this work may use */
    public static function names(array $mission, array $types): array
    {
        if (!in_array('work_folder', $types, true)) {
            return [];
        }

        $configuration = $mission['payload']['configuration'] ?? [];
        $ticked = array_values(array_intersect(self::NAMES, (array) ($configuration['gestures'] ?? [])));
        // With no one to approve (a routine), a gesture that waits for an approval is left out (lot 4).
        if (($configuration['unattended'] ?? false) === true) {
            $ticked = array_values(array_diff($ticked, (array) ($configuration['gestures_ask'] ?? [])));
        }

        // In a process step, the mail its next approval shows and sends (lot 2, 15/11).
        $mail = ($mission['payload']['created_by_trigger'] ?? '') === 'process' ? [self::MAIL] : [];
        if ($ticked === []) {
            return $mail;
        }

        return [...$ticked, ...$mail, self::PLAN, ...(MissionWaits::canWait($mission) ? [self::WAIT] : [])];
    }

    /** @return array<string,mixed> */
    public static function tool(string $name): array
    {
        if ($name === self::WAIT) {
            return MissionWaits::tool();
        }
        if ($name === self::PLAN) {
            return MissionPlans::tool();
        }
        [$description, $properties, $required] = match ($name) {
            self::GIVE => [
                'Confie une tâche du dossier de ce travail à une personne ou à un poste, avec un délai : elle la reçoit dans « Mes tâches », '
                    . 'par la cloche et par e-mail, et la tâche apparaît dans le dossier. Pour ce qu’un humain doit faire, pas pour ce que tu fais toi-même.',
                [
                    'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                    'details' => ['type' => 'string', 'maxLength' => 4000, 'description' => 'Ce qu’il faut faire, et ce qui dira que c’est fait.'],
                    'to' => self::TO, 'due_days' => self::DUE,
                ],
                ['title', 'to'],
            ],
            self::APPROVAL => [
                'Demande à une personne ou à un poste de valider ou de refuser quelque chose, avec une raison en cas de refus : '
                    . 'la demande arrive dans « Mes tâches » et dans le dossier. Tu n’as pas la réponse tout de suite ; ne fais pas comme si c’était validé.',
                [
                    'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Ce qui est à valider, en une ligne.'],
                    'details' => ['type' => 'string', 'maxLength' => 4000], 'to' => self::TO, 'due_days' => self::DUE,
                ],
                ['subject', 'to'],
            ],
            self::NOTIFY => [
                'Prévient une personne, ou toutes celles qui tiennent un poste, par la cloche et par e-mail, avec un lien vers le dossier.',
                ['to' => self::TO, 'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500]],
                ['to', 'message'],
            ],
            self::STAGE => [
                'Pose l’étape où en est le dossier de ce travail (par exemple « Qualification », « Devis envoyé ») : elle s’affiche sur le tableau des dossiers.',
                ['stage' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 60]],
                ['stage'],
            ],
            self::SUBFOLDERS => [
                'Crée des sous-dossiers (projets) dans le dossier de ce travail ; un nom qui existe déjà est laissé tel quel.',
                ['names' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120]]],
                ['names'],
            ],
            self::MAIL => [
                'Prépare le mail que la personne qui valide l’étape suivante du processus relira, corrigera si besoin et enverra '
                    . 'depuis Portia avec son propre compte. Tu n’envoies rien : écris le mail entier (adresse du destinataire, objet, texte), '
                    . 'prêt à partir. Le dernier mail préparé dans ce travail est celui qui compte. Ne dis jamais qu’il est envoyé.',
                [
                    'to' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 254, 'description' => 'L’adresse e-mail du destinataire.'],
                    'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                    'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20000, 'description' => 'Le texte du mail, en texte simple.'],
                ],
                ['to', 'subject', 'body'],
            ],
            default => throw new MissionException('tool_not_allowed', 403),
        };

        return [
            'handler' => 'gesture', 'read_only' => false, 'preauthorized' => true, 'credits' => 0,
            'label' => self::LABELS[$name], 'description' => $description,
            'parameters' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
        ];
    }

    /** @return array{output:string,credits:float} */
    public function run(array $mission, string $name, array $arguments, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $folder = $this->folder($mission, $workspace, $user);
        $result = match ($name) {
            self::GIVE => $this->give($mission, $folder, $user, (string) $arguments['title'], $arguments, []),
            self::APPROVAL => $this->give($mission, $folder, $user, (string) $arguments['subject'], $arguments, ['process_kind' => 'approval']),
            self::NOTIFY => $this->notify($mission, $folder, (string) $arguments['to'], trim((string) $arguments['message'])),
            self::STAGE => ['stage' => $this->stages->set($folder, $user, (string) $arguments['stage'], self::agentName($mission))['stage'] ?? ''],
            self::SUBFOLDERS => $this->subfolders($folder, $user, (array) $arguments['names']),
            self::WAIT => $this->waits?->wait($mission, $arguments, $folder) ?? throw new MissionException('tool_not_allowed', 403),
            self::PLAN => $this->plans?->keep($mission, $arguments, $folder) ?? throw new MissionException('tool_not_allowed', 403),
            self::MAIL => $this->prepareMail($mission, $arguments),
            default => throw new MissionException('tool_not_allowed', 403),
        };

        return ['output' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'credits' => 0.0];
    }

    /** @return array<string,string> */
    private function prepareMail(array $mission, array $arguments): array
    {
        $to = trim((string) $arguments['to']);
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false || $this->store === null) {
            throw new MissionException('invalid_tool_input', 422, 'Donne une adresse e-mail valide du destinataire.');
        }
        $mail = ['to' => $to, 'subject' => trim((string) $arguments['subject']), 'body' => trim((string) $arguments['body'])];
        $this->store->create(self::MAIL, (string) $mission['workspace_id'], (string) $mission['owner_id'],
            'mail:' . $mission['id'] . ':' . hash('sha256', (string) json_encode($mail)), $mail, (string) $mission['id'], 'active');

        return ['status' => 'prepared', 'note' => 'Le mail attend la validation de l’étape suivante : ne dis pas qu’il est envoyé.'];
    }

    private function folder(array $mission, WorkspaceEntity $workspace, UserEntity $user): WorkFolderEntity
    {
        foreach ($mission['payload']['sources'] ?? [] as $source) {
            if (($source['type'] ?? '') === 'work_folder') {
                $folder = $this->access->sources([$source], $workspace, $user)[0] ?? null;
                if ($folder instanceof WorkFolderEntity) {
                    return $folder;
                }
            }
        }
        throw new MissionException('selected_source_required', 422, 'Ce travail n’a pas de dossier : dis-le à la personne au lieu de réessayer.');
    }

    /** @return array<string,mixed> */
    private function give(array $mission, WorkFolderEntity $folder, UserEntity $user, string $title, array $arguments, array $kind): array
    {
        $assignee = $this->people($folder, (string) $arguments['to'])[0];
        $place = $this->taskFolder($mission, $folder, $user);
        $title = trim($title);
        $details = trim((string) ($arguments['details'] ?? ''));
        $document = new DocumentEntity($place->getWorkspace(), $user, new Model(null), new Title($title));
        $document->setContent(new Content(''));
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setWorkFolder($place);
        $task = new WorkFolderTaskEntity($place, $title, $document, $user);
        $task->setDescription($details !== '' ? $details : null)->setAssignee($assignee)->setMetadata([
            'agent_mission' => (string) $mission['id'], 'process_name' => self::agentName($mission),
        ] + $kind);
        $days = (int) ($arguments['due_days'] ?? 0);
        if ($days > 0) {
            $task->setDueAt((new DateTime())->setTimestamp(ProcessSteps::dueAt(time(), $days, false)));
        }
        $document->setExternalId(new ExternalId('work-folder-task:' . (string) $task->getId() . ':document'));
        $document->addMeta('work_folder_id', (string) $place->getId())
            ->addMeta('work_folder_name', $place->getName())
            ->addMeta('work_folder_task_id', (string) $task->getId());
        $this->documents->add($document);
        $this->tasks->add($task)->flush();
        // Told even when it is the person who launched the work: the Agent gives it, at its turn.
        $this->notices->fromAgent($task, self::agentName($mission));

        return ['task_id' => (string) $task->getId(), 'to' => self::nameOf($assignee), 'due_at' => $task->getDueAt()?->format('Y-m-d')];
    }

    /** @return array<string,mixed> */
    private function notify(array $mission, WorkFolderEntity $folder, string $to, string $message): array
    {
        $agent = self::agentName($mission);
        $told = [];
        foreach ($this->people($folder, $to, true) as $person) {
            $this->notices->notice($person, $folder, 'agent', static fn (): string => $agent . ' : ' . $message);
            $told[] = self::nameOf($person);
        }

        return ['told' => $told];
    }

    /** @return array<string,mixed> */
    private function subfolders(WorkFolderEntity $folder, UserEntity $user, array $names): array
    {
        $names = array_values(array_unique(array_filter(array_map(static fn ($name): string => mb_substr(trim((string) $name), 0, 120), $names))));
        try {
            $made = $this->folderWork->apply(['subfolders' => $names], $folder, $user)['made'];
        } catch (\RuntimeException) {
            throw new MissionException('folder_forbidden', 403, 'La personne qui a lancé ce travail ne peut pas créer de dossier ici : dis-le-lui.');
        }

        return ['made' => $made, 'already_there' => array_values(array_diff($names, $made))];
    }

    /**
     * Who « to » names, among those who may hold a task in the folder: a person by name or e-mail, else everyone
     * holding the position. Without a match, the Agent is told who it may name, and tries again.
     *
     * @return non-empty-list<UserEntity>
     */
    private function people(WorkFolderEntity $folder, string $to, bool $everyHolder = false): array
    {
        $wanted = mb_strtolower(trim($to));
        $candidates = $this->assignees->candidates($folder);
        foreach ($candidates as $candidate) {
            if ($wanted !== '' && in_array($wanted, [mb_strtolower(self::nameOf($candidate)), mb_strtolower((string) $candidate->getEmail()?->value)], true)) {
                return [$candidate];
            }
        }
        $settings = $this->agents?->audience()->settings($folder->getWorkspace()) ?? ['positions' => [], 'members' => []];
        $positions = [];
        foreach ($settings['positions'] as $position) {
            $positions[] = (string) $position['name'];
            if (mb_strtolower(trim((string) $position['name'])) !== $wanted) {
                continue;
            }
            $holders = array_values(array_filter($candidates, static fn (UserEntity $candidate): bool
                => in_array((string) $position['id'], AgentAudience::held($settings['members'], (string) $candidate->getId()), true)));
            if ($holders !== []) {
                return $everyHolder ? $holders : [$holders[0]];
            }
            throw new MissionException('no_one_holds_position', 422, 'Personne ne tient encore le poste « ' . $position['name'] . ' » dans ce dossier : demande à la personne à qui t’adresser.');
        }
        throw new MissionException('person_not_found', 422, 'Personne ne s’appelle « ' . $to . ' » ici. Personnes : '
            . implode(', ', array_slice(array_map(self::nameOf(...), $candidates), 0, 30))
            . ($positions !== [] ? '. Postes : ' . implode(', ', array_slice($positions, 0, 30)) : '') . '.');
    }

    /** A task lives in a project: the folder itself, or the Agent's project beneath a client, made once. */
    private function taskFolder(array $mission, WorkFolderEntity $folder, UserEntity $user): WorkFolderEntity
    {
        if ($folder->getType() === WorkFolderType::PROJECT) {
            return $folder;
        }
        $name = self::agentName($mission);
        foreach ($this->folders->filterByParent($folder)->filterNotTrashed() as $child) {
            if ($child->getType() === WorkFolderType::PROJECT && mb_strtolower($child->getName()) === mb_strtolower($name)) {
                return $child;
            }
        }
        try {
            $project = $this->folderService->create($folder->getWorkspace(), WorkFolderType::PROJECT, $name, $user, parent: $folder);
        } catch (\Throwable) {
            throw new MissionException('folder_forbidden', 403, 'Impossible de créer le projet des tâches dans ce dossier : dis-le à la personne.');
        }
        $this->sourceEvents?->folderCreated($project);

        return $project;
    }

    private static function agentName(array $mission): string
    {
        $label = trim((string) ($mission['payload']['configuration']['agent_label'] ?? ''));

        return $label !== '' ? mb_substr($label, 0, 120) : 'Agent';
    }

    private static function nameOf(UserEntity $person): string
    {
        return trim($person->getFirstName()->value . ' ' . $person->getLastName()->value);
    }
}
