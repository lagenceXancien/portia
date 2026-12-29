<?php

declare(strict_types=1);

namespace Presentation\Services;

use Access\Application\Services\AccessGrantManager;
use Access\Domain\ValueObjects\AccessRole;
use AgentWork\Application\AgentAudience;
use AgentWork\Application\AgentDefinitions;
use AgentWork\Application\MissionContext;
use AgentWork\Application\MissionService;
use AgentWork\Application\MissionTools;
use AgentWork\Domain\AuthorizationMode;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Validation\ValidationException;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What each block of a process does when its turn comes, and how its end is seen (trou n°13).
 * start() returns what the step keeps (its task, its mission, its time); outcome() reads it back:
 * null while it waits, the arrow to follow (next, yes, no), or « !reason » when the run must stop.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.StaticAccess)
 * @SuppressWarnings(PHPMD.TooManyMethods)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class ProcessSteps
{
    /** How « If » reads a yes / no value (07/11). */
    private const YES_NO_WORDS = [
        'oui' => 'yes', 'vrai' => 'yes', 'true' => 'yes', 'non' => 'no', 'faux' => 'no', 'false' => 'no',
    ];

    /** A call that writes in an application, noted before it leaves (28/12). */
    private const CALL = 'process_action';

    /** The port a chain approval answers while people are still to come: not an arrow, the next task. */
    public const PASS_ON = '~pass_on';
    /** The client's answer never came in time (08/11): the step goes on by the port that follows. */
    public const SILENT = '~silent:';
    /** The event an « opens when » step waited for came (08/11): its work starts now. */
    public const OPEN = '~open';
    /** A meeting came (08/11): the port says which, for the tasks decided in it. */
    public const HELD_PORT = '~held:';
    /** The record that ties an Agent's question to the task it became (17/11), keyed by the operation. */
    public const AGENT_QUESTION = 'agent_question';

    /** @SuppressWarnings(PHPMD.ExcessiveParameterList) */
    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $documents,
        private TaskAssignee $assignees,
        private TaskNotices $notices,
        private MissionStore $store,
        private EntityManagerInterface $entityManager,
        private ?MissionService $missions = null,
        private ?AgentDefinitions $agents = null,
        private ?ProcessFolders $folderWork = null,
        private ?DocumentTemplates $documentTemplates = null,
        private ?ProcessActions $actions = null,
        private ?AccessGrantManager $grants = null,
    ) {
    }

    /** Before a launch: every Agent of the process exists and may work alone. */
    public function assertAgents(array $nodes, WorkFolderEntity $folder, UserEntity $launcher): void
    {
        foreach ($nodes as $node) {
            if ($node['type'] !== 'agent') {
                continue;
            }
            if ($this->agents === null) {
                throw new RuntimeException('agent_unavailable');
            }
            $agent = $this->agents->resolveForMission($node['config']['agent_id'], $folder->getWorkspace(), $launcher);
            AgentDefinitions::authorizationMode($agent['definition'], null, true);
        }
    }

    /** @return array<string, mixed> what the step keeps; a RuntimeException names why it cannot start */
    public function start(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $node = self::filled($node, (array) ($run['payload']['answers'] ?? []));
        $started = $this->begin($run, $node, $folder, $launcher);
        // « Forbidden » (06/11): kept on the step, so that no one answers in their place either.
        $forbidden = $this->forbidden($run, $node, $folder, $launcher);

        return $forbidden === [] ? $started : $started + ['forbidden' => self::ids($forbidden)];
    }

    private function begin(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        return match ($node['type']) {
            'approval' => ($node['config']['mode'] ?? 'one') === 'one'
                ? $this->task($run, $node, $folder, $launcher)
                : $this->approvals($run, $node, $folder, $launcher),
            'document' => $this->startDocument($run, $node, $folder, $launcher),
            'meeting' => $this->startMeeting($run, $node, $folder, $launcher),
            'task', 'choice', 'designate', 'present', 'ask', 'share' => $this->task($run, $node, $folder, $launcher),
            'client' => $this->startClient($run, $node, $folder, $launcher),
            'agent' => $this->startAgent($run, $node, $folder, $launcher),
            'action' => $this->act($run, $node, $folder, $launcher),
            'notify' => $this->notify($run, $node, $folder, $launcher),
            'folder' => $this->folderWork?->apply($node['config'], $folder, $launcher)
                ?? throw new RuntimeException('folder_forbidden'),
            'if' => ['result' => self::decided(
                $node['config'],
                ProcessValues::visible((array) ($run['payload']['answers'] ?? []), $node),
            )],
            'wait' => isset($node['config']['event'])
                ? $this->waitTask($run, $node, $folder, $launcher, ['process_wait_event' => (string) $node['config']['event']])
                : ['until' => ProcessClock::now() + 86400 * $node['config']['days'] + 3600 * $node['config']['hours']],
            default => [],
        };
    }

    /** A document step: drafts from template first if configured, and marks whether it awaits a deposited document. */
    private function startDocument(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $drafted = isset($node['config']['template']) ? $this->drafted($node, $folder, $launcher) : [];
        $extra = isset($drafted['document_id'])
            ? ['process_document_id' => $drafted['document_id']]
            : ['process_awaits_document' => true];

        return $this->task($run, $node, $folder, $launcher, $extra) + $drafted;
    }

    /** A meeting step: stores its planned timestamp both on the step and on its task metadata. */
    private function startMeeting(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $meetAt = isset($node['config']['meet']) ? self::meetAt($node['config']['meet']) : null;
        $extra = $meetAt !== null ? ['process_meet_at' => $meetAt] : [];

        return $this->task($run, $node, $folder, $launcher, $extra) + ($meetAt !== null ? ['meet_at' => $meetAt] : []);
    }

    /**
     * « Client's answer » (08/12): becomes a task in My tasks for whoever follows the client (explicit `who`,
     * else the incoming step's assignee, else the launcher), with yes / no / changes buttons and a note.
     */
    private function startClient(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $canRefuse = false;
        foreach ((array) ($run['payload']['edges'] ?? []) as $edge) {
            if (($edge['from'] ?? '') === $node['id'] && ($edge['port'] ?? '') === 'refused') {
                $canRefuse = true;
                break;
            }
        }

        return $this->waitTask($run, $node, $folder, $launcher, [
            'process_client' => [
                'from' => (string) ($node['config']['from'] ?? ''),
                'can_refuse' => $canRefuse,
            ],
        ]);
    }

    /** Creates the task in My tasks for a step waiting on an external answer or event (08/12). */
    public function waitTask(
        array $run,
        array $node,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        array $extraKind = [],
    ): array {
        if (empty($run['id'])) {
            return [];
        }
        $who = is_array($node['config']['who'] ?? null)
            ? $node['config']['who']
            : (is_array($node['config']['remind_who'] ?? null)
                ? $node['config']['remind_who']
                : $this->followerWho($run, (string) $node['id'], $folder, $launcher));
        $prepared = [
            'config' => ['who' => $who, 'due_days' => (int) ($node['config']['due_days'] ?? 0)] + (array) ($node['config'] ?? []),
        ] + $node;

        return $this->task($run, $prepared, $folder, $launcher, $extraKind);
    }

    /** Who follows the folder/client right before this wait step: incoming step's `who` or assignee, else last human step, else launcher. */
    private function followerWho(array $run, string $nodeId, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $nodes = (array) ($run['payload']['nodes'] ?? []);
        $steps = (array) ($run['payload']['steps'] ?? []);
        $roles = (array) ($run['payload']['roles'] ?? []);
        $precedingNodeIds = [];
        foreach ((array) ($run['payload']['edges'] ?? []) as $edge) {
            if (($edge['to'] ?? '') === $nodeId && !empty($edge['from'])) {
                $precedingNodeIds[] = (string) $edge['from'];
            }
        }
        foreach (array_reverse((array) ($run['payload']['history'] ?? [])) as $entry) {
            $from = (string) ($entry['node'] ?? '');
            if ($from !== '') {
                $precedingNodeIds[] = $from;
            }
        }
        $allowed = array_map(static fn (UserEntity $one): string => (string) $one->getId(), $this->assignees->candidates($folder));
        foreach (array_unique($precedingNodeIds) as $from) {
            $step = $steps[$from] ?? null;
            if (!is_array($step)) {
                continue;
            }
            $prevWho = $nodes[$from]['config']['who'] ?? null;
            if (is_array($prevWho) && $this->people([$prevWho], $folder, $launcher, $roles) !== []) {
                return $prevWho;
            }
            foreach ((array) ($step['assignees'] ?? array_filter([$step['assignee'] ?? null])) as $id) {
                if (in_array((string) $id, $allowed, true)) {
                    return ['type' => 'user', 'id' => (string) $id];
                }
            }
        }

        return ['type' => 'launcher', 'id' => null];
    }

    /**
     * The block with its {information} filled (07/11): each « {question} » of its name, message or instruction
     * becomes the answer given at launch. One not asked stays as written.
     */
    public static function filled(array $node, array $answers): array
    {
        // An « If » shows its condition as written: « {digital} = oui » stays legible.
        if ($node['type'] === 'if') {
            return $node;
        }
        $values = [];
        foreach (ProcessValues::visible($answers, $node) as $answer) {
            $values[ProcessTags::key((string) $answer['label'])] = self::shown($answer);
        }
        if ($values === []) {
            return $node;
        }
        $fill = static fn (string $text): string => (string) preg_replace_callback(
            '/\{([^{}\n]{1,60})\}/u',
            static fn (array $match): string => $values[ProcessTags::key($match[1])] ?? $match[0],
            $text,
        );
        $node['label'] = $fill((string) $node['label']);
        // « ranger dans : {Équipe} » (11/11): the team is an answer, chosen while the process runs.
        // « nom : {Nom du prospect} » (08/12): the folder a run opens is named by an answer.
        foreach (['message', 'prompt', 'team', 'name'] as $key) {
            if (is_string($node['config'][$key] ?? null)) {
                $node['config'][$key] = $fill($node['config'][$key]);
            }
        }
        if (is_array($node['config']['subfolders'] ?? null)) {
            $node['config']['subfolders'] = array_map(
                static fn (mixed $name): string => $fill((string) $name),
                $node['config']['subfolders'],
            );
        }
        // The fields of an action (08/12), as they read; what is sent is worked out apart (ProcessValues, 28/12).
        foreach ((array) ($node['config']['arguments'] ?? []) as $field => $value) {
            $node['config']['arguments'][$field] = $fill((string) $value);
        }

        return $node;
    }

    /** A value as a title or a question shows it: what a step looked for and did not find says so (29/12). */
    private static function shown(array $answer): string
    {
        return isset($answer['by']) && trim((string) $answer['value']) === ''
            ? __('(nothing found)')
            : self::said(['whole' => null] + $answer);
    }

    /** An answer as people write it: « Oui », a date with its day first (11/11). Its whole text when it is kept. */
    public static function said(array $answer): string
    {
        $value = (string) ($answer['whole'] ?? $answer['value']);
        if ($answer['type'] === 'yesno') {
            return $value === 'yes' ? __('Yes') : ($value === 'no' ? __('No') : '');
        }
        if ($answer['type'] === 'date' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $day)) {
            return $day[3] . '/' . $day[2] . '/' . $day[1];
        }

        return $value;
    }

    /**
     * « If » (07/11): yes when the answer given at launch meets the condition. Numbers are compared as
     * numbers (« 5 000 000 », « 6 mois »); words, accents and case aside; a yes / no answer by oui, non,
     * yes or no. An answer not given is empty.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    public static function decided(array $config, array $answers): string
    {
        $given = '';
        foreach ($answers as $answer) {
            if (ProcessTags::key((string) $answer['label']) === ProcessTags::key((string) $config['question'])) {
                // An answer whose step works again without giving it (28/12) is not an answer any more.
                $given = empty($answer['stale']) ? (string) ($answer['whole'] ?? $answer['value']) : '';
            }
        }
        $wanted = ProcessTags::plain((string) $config['value']);
        $wanted = self::YES_NO_WORDS[$wanted] ?? $wanted;
        $left = self::number($given);
        $right = self::number((string) $config['value']);
        $numbers = $left !== null && $right !== null;
        $same = $numbers ? $left === $right : ProcessTags::plain($given) === $wanted;
        $met = match ($config['op']) {
            '=' => $same,
            '!=' => !$same,
            '>' => $numbers && $left > $right,
            '>=' => $numbers && $left >= $right,
            '<' => $numbers && $left < $right,
            '<=' => $numbers && $left <= $right,
            'has' => $wanted !== '' && str_contains(ProcessTags::plain($given), $wanted),
            default => false,
        };

        return $met ? 'yes' : 'no';
    }

    /** The way an « If » not reached yet will take, once its question is answered; null while nobody answered it. */
    public static function foreseen(array $node, array $answers): ?string
    {
        if (($node['type'] ?? '') !== 'if') {
            return null;
        }
        foreach ($answers as $answer) {
            $question = ProcessTags::key((string) $node['config']['question']);
            $asked = ProcessTags::key((string) $answer['label']) === $question;
            if ($asked && trim((string) $answer['value']) !== '') {
                return self::decided($node['config'], $answers);
            }
        }

        return null;
    }

    /** « 5 000 000 », « 6 mois », « 12,5 »: the number written first, if any. */
    private static function number(string $text): ?float
    {
        $text = (string) preg_replace('/(?<=\d)[\s\x{00A0}\x{202F}](?=\d)/u', '', $text);

        return preg_match('/-?\d+(?:[.,]\d+)?/', $text, $match) ? (float) str_replace(',', '.', $match[0]) : null;
    }

    /**
     * $folders: the run's folder, then the one its tasks go in when they differ.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    public function outcome(array $node, array $step, array $folders, bool $working = false): ?string
    {
        // Skipped by hand, or on demand and never asked for (08/11).
        if (isset($step['skipped']) || !empty($step['not_asked'])) {
            return 'next';
        }
        $folder = $folders[0];
        if (isset($node['config']['when']) && !isset($step['opened'])) {
            return $this->eventOutcome($node['config']['when'], $folders, (int) $step['started_at']) === 'next'
                ? self::OPEN
                : null;
        }
        return match ($node['type']) {
            'approval' => isset($step['task_ids'])
                ? $this->approvalOutcome((string) $node['config']['mode'], $step)
                : $this->taskOutcome('approval', (string) ($step['task_id'] ?? '')),
            'task', 'choice', 'designate' => isset($step['task_ids'])
                ? $this->eachOutcome($node['type'], $step['task_ids'])
                : $this->taskOutcome($node['type'], (string) ($step['task_id'] ?? '')),
            'agent' => $this->missionOutcome($folder, (string) ($step['mission_id'] ?? '')),
            // Run, or approved and then run (PASS_ON), or refused (08/12).
            'action' => isset($step['done_at']) ? 'next' : match ($this->taskOutcome('approval', (string) ($step['task_id'] ?? ''))) {
                'yes' => self::PASS_ON,
                null => null,
                '!task_missing' => '!task_missing',
                default => '!refused',
            },
            // Answered in the folder (08/11); its task closed without the answers stops it.
            'ask' => isset($step['filled']) ? 'next' : (
                $this->eachOutcome('task', (array) ($step['task_ids'] ?? [$step['task_id'] ?? ''])) === 'next'
                    ? '!no_answer'
                    : null
            ),
            'meeting', 'document', 'present' => $this->heldOutcome($node['type'], $step, $folders),
            // An answer received outside Portia (08/11) counts as the client's own; its wait task closes as done.
            'client' => $this->finishWaitTask($step, $step['answer']['port']
                ?? $this->clientOutcome($folders, (int) $step['started_at'])
                ?? self::silence($node['config'], $step, $working)),
            'wait' => isset($node['config']['event'])
                ? $this->finishWaitTask($step, $this->eventOutcome($node['config']['event'], $folders, (int) $step['started_at']))
                : (ProcessClock::now() >= (int) ($step['until'] ?? 0) ? 'next' : null),
            'if' => $step['result'] ?? 'no',
            // « Share out » (11/11): over once its tasks are handed out; its own task closed without that stops it.
            'share' => isset($step['shared']) ? 'next' : (
                $this->eachOutcome('task', (array) ($step['task_ids'] ?? [$step['task_id'] ?? ''])) === 'next'
                    ? '!no_share'
                    : null
            ),
            'end' => 'end',
            default => 'next',
        };
    }

    /** @param callable():string $line */
    public function tell(UserEntity $person, WorkFolderEntity $folder, callable $line): void
    {
        $this->notices->notice($person, $folder, 'process', $line);
    }

    /**
     * The person behind « who »: the launcher, a named member, whoever holds the position, or the person
     * a Designate step of the run chose for the role ($roles: role => user id).
     */
    public function person(array $who, WorkFolderEntity $folder, UserEntity $launcher, array $roles = []): UserEntity
    {
        return $this->people([$who], $folder, $launcher, $roles)[0] ?? throw new RuntimeException('no_one');
    }

    /**
     * Everyone behind these « who », each once: every holder of a position, not only the first.
     *
     * @return list<UserEntity>
     */
    public function people(array $whos, WorkFolderEntity $folder, UserEntity $launcher, array $roles = []): array
    {
        $members = $this->agents?->audience()->settings($folder->getWorkspace())['members'] ?? [];
        $found = [];
        foreach ($whos as $who) {
            if ($who['type'] === 'launcher') {
                $found[(string) $launcher->getId()] = $launcher;
                continue;
            }
            $wanted = $who['type'] === 'role' ? ($roles[mb_strtolower((string) $who['id'])] ?? null) : $who['id'];
            foreach ($this->assignees->candidates($folder) as $candidate) {
                $candidateId = (string) $candidate->getId();
                $match = $who['type'] === 'position'
                    ? in_array($wanted, AgentAudience::held($members, $candidateId), true)
                    : $candidateId === $wanted;
                if ($match) {
                    $found[$candidateId] = $candidate;
                }
            }
        }

        return array_values($found);
    }

    /**
     * Everyone in the workspace matching these « who », regardless of whether they can see the folder.
     *
     * @return list<UserEntity>
     */
    public function workspacePeople(array $whos, WorkFolderEntity $folder, UserEntity $launcher, array $roles = []): array
    {
        $workspace = $folder->getWorkspace();
        $all = [$workspace->getOwner()];
        foreach ($workspace->getUsers() as $member) {
            $all[] = $member;
        }
        $members = $this->agents?->audience()->settings($workspace)['members'] ?? [];
        $found = [];
        foreach ($whos as $who) {
            if ($who['type'] === 'launcher') {
                $found[(string) $launcher->getId()] = $launcher;
                continue;
            }
            $wanted = $who['type'] === 'role' ? ($roles[mb_strtolower((string) $who['id'])] ?? null) : $who['id'];
            foreach ($all as $member) {
                $memberId = (string) $member->getId();
                $match = $who['type'] === 'position'
                    ? in_array($wanted, AgentAudience::held($members, $memberId), true)
                    : $memberId === $wanted;
                if ($match) {
                    $found[$memberId] = $member;
                }
            }
        }

        return array_values($found);
    }

    /**
     * Workspace members matching these « who » who cannot see the folder (and are not forbidden).
     *
     * @param list<string> $forbiddenIds
     * @return list<array{id: string, name: string}>
     */
    public function missingAccess(
        array $whos,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        array $roles = [],
        array $forbiddenIds = [],
    ): array {
        $accessibleIds = self::ids($this->people($whos, $folder, $launcher, $roles));
        $missing = [];
        foreach ($this->workspacePeople($whos, $folder, $launcher, $roles) as $person) {
            $id = (string) $person->getId();
            if (!in_array($id, $accessibleIds, true) && !in_array($id, $forbiddenIds, true)) {
                $missing[] = ['id' => $id, 'name' => self::name($person)];
            }
        }

        return $missing;
    }

    /**
     * Recomputes the accessible candidate list for an active « Designate » or « Share out » step.
     *
     * @return list<array{id: string, name: string}>
     */
    public function candidatesFor(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $roles = (array) ($run['payload']['roles'] ?? []);
        $type = (string) ($node['type'] ?? '');
        if ($type === 'designate') {
            $people = $this->people((array) ($node['config']['among'] ?? []), $folder, $launcher, $roles);
        } elseif ($type === 'share') {
            $among = (array) ($node['config']['among'] ?? []);
            $people = $among === []
                ? $this->assignees->candidates($folder)
                : $this->people($among, $folder, $launcher, $roles);
        } else {
            return [];
        }

        return array_map(
            static fn (UserEntity $person): array => [
                'id' => (string) $person->getId(),
                'name' => self::name($person),
            ],
            $people,
        );
    }

    /**
     * Returns the user IDs currently eligible to be assigned to this step's task(s)
     * (excluding candidate-only pools like designate/share `among`).
     *
     * @return list<string>
     */
    public function eligibleWhoIds(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        if (!isset($node['config']['who'])) {
            return [];
        }
        $roles = (array) ($run['payload']['roles'] ?? []);
        $others = ($node['type'] ?? '') === 'approval' ? [] : (array) ($node['config']['others'] ?? []);
        $whos = [$node['config']['who'], ...$others];
        $banned = self::ids($this->forbidden($run, $node, $folder, $launcher));

        return array_values(array_diff(
            self::ids($this->people($whos, $folder, $launcher, $roles)),
            $banned,
        ));
    }

    /**
     * @param list<array{id: string, name: string}> $base
     * @param list<array{id: string, name: string}> $extra
     * @return list<array{id: string, name: string}>
     */
    private static function mergeMissingAccess(array $base, array $extra): array
    {
        $seen = [];
        $merged = [];
        foreach ([...$base, ...$extra] as $entry) {
            $id = (string) ($entry['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $merged[] = $entry;
        }

        return $merged;
    }

    /** Grants Editor access on the project folder to a workspace member. */
    public function grantFolderAccess(UserEntity $actor, WorkFolderEntity $folder, UserEntity $member): void
    {
        if ($this->grants === null) {
            throw new ValidationException(__('Project access cannot be updated here.'), 'node');
        }
        try {
            $this->grants->setUserGrant($actor, $folder, $member, AccessRole::EDITOR);
        } catch (DomainException $error) {
            throw new ValidationException(
                __('You cannot share this project. Ask its owner to share it, or reassign the step.'),
                'node',
                previous: $error,
            );
        }
    }

    /** Resolves a folder-accessible assignee by user id. */
    public function resolveAssignee(string $userId, WorkFolderEntity $folder): UserEntity
    {
        $person = $this->assignees->resolve($userId, $folder);
        if ($person === null) {
            throw new ValidationException(__('Choose a person to reassign this step to.'), 'person');
        }

        return $person;
    }

    /** @param list<UserEntity> $people */
    public function notifyAssigned(WorkFolderTaskEntity $task, UserEntity $actor, array $people): void
    {
        $this->notices->assigned($task, $actor, $people);
    }

    /**
     * Creates an actionable alert task in « My tasks » for the launcher when one or more holders
     * lack access to the project folder, with Share project and Reassign controls.
     *
     * @param list<array{id: string, name: string}> $missing
     */
    public function accessAlertTask(
        array $run,
        array $node,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        array $missing,
    ): WorkFolderTaskEntity {
        $names = implode(', ', array_column($missing, 'name'));
        $stepLabel = $node['label'] !== '' ? $node['label'] : (string) $run['payload']['name'];
        $folderName = $folder->getName();
        $title = mb_substr($this->notices->within($launcher, static fn (): string => __(
            ':names cannot see “:folder” for “:step”',
            [':names' => $names, ':folder' => $folderName, ':step' => $stepLabel],
        )), 0, 255);
        $description = $this->notices->within($launcher, static fn (): string => __(
            'Share the project with :names or reassign “:step” to someone else.',
            [':names' => $names, ':step' => $stepLabel],
        ));
        $candidates = array_map(
            static fn (UserEntity $person): array => ['id' => (string) $person->getId(), 'name' => self::name($person)],
            $this->assignees->candidates($folder),
        );
        $document = new DocumentEntity($folder->getWorkspace(), $launcher, new Model(null), new Title($title));
        $document->setContent(new Content($description));
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setWorkFolder($folder);
        $task = new WorkFolderTaskEntity($folder, $title, $document, $launcher);
        $task->setDescription($description)
            ->setPriority(WorkFolderTaskPriority::HIGH)
            ->setAssignee($launcher)
            ->setMetadata([
                'process_run' => $run['id'],
                'process_node' => $node['id'],
                'process_kind' => 'access',
                'process_name' => $run['payload']['name'],
                'process_missing_access' => $missing,
                'process_candidates' => $candidates,
            ] + FolderProgress::position($run, (string) $node['id']));
        $document->setExternalId(new ExternalId('work-folder-task:' . (string) $task->getId() . ':document'));
        $document->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_name', $folder->getName())
            ->addMeta('work_folder_task_id', (string) $task->getId());
        $this->documents->add($document);
        $this->tasks->add($task)->flush();
        $this->tell($launcher, $folder, static fn (): string => __(
            ':names cannot see “:folder” for “:step” in “:process”. Share the project or reassign the step.',
            [':names' => $names, ':folder' => $folderName, ':step' => $stepLabel, ':process' => (string) $run['payload']['name']],
        ));

        return $task;
    }

    /**
     * Whether the person is among these launchers before any project is chosen (the Chat's home):
     * named, holding a named position, or « whoever launches ». A role is only known in a project.
     */
    public function names(array $whos, WorkspaceEntity $workspace, UserEntity $person): bool
    {
        $id = (string) $person->getId();
        $members = null;
        foreach ($whos as $who) {
            if ($who['type'] === 'launcher' || ($who['type'] === 'user' && (string) $who['id'] === $id)) {
                return true;
            }
            if ($who['type'] === 'position') {
                $members ??= $this->agents?->audience()->settings($workspace)['members'] ?? [];
                if (in_array($who['id'], AgentAudience::held($members, $id), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array{task_id: string, assignee: string, assignee_name: string} */
    /** @return null|array{to:string,subject:string,body:string} the last mail the Agent steps of this run prepared */
    private function preparedMail(array $run): ?array
    {
        $latest = null;
        foreach ((array) ($run['payload']['steps'] ?? []) as $step) {
            $missionId = (string) ($step['mission_id'] ?? '');
            if ($missionId === '') {
                continue;
            }
            $mail = $this->store->list(\AgentWork\Application\MissionGestures::MAIL, (string) $run['workspace_id'], $missionId, 1)[0] ?? null;
            if ($mail !== null && ($latest === null || $mail['created_at'] >= $latest['created_at'])) {
                $latest = $mail;
            }
        }

        return $latest === null ? null : [
            'to' => (string) $latest['payload']['to'], 'subject' => (string) $latest['payload']['subject'], 'body' => (string) $latest['payload']['body'],
        ];
    }

    private function task(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher, array $extraKind = []): array
    {
        $roles = (array) ($run['payload']['roles'] ?? []);
        // An approval for one person keeps its « who » alone; its others are for the other modes.
        $others = $node['type'] === 'approval' ? [] : (array) ($node['config']['others'] ?? []);
        $whos = [$node['config']['who'], ...$others];
        $banned = self::ids($this->forbidden($run, $node, $folder, $launcher));
        $people = count($whos) > 1 ? $this->everyone($run, $node, $whos, $folder, $launcher) : [];
        $eligible = $people === [] ? $this->allowed($run, $node, $whos, $folder, $launcher) : [];
        $missing = $this->missingAccess($whos, $folder, $launcher, $roles, $banned);
        $assignMode = (string) ($node['config']['assign'] ?? 'all');
        $assigned = $people !== [] ? [] : (
            $assignMode === 'one' && count($eligible) > 1
                ? [self::pickBalanced($eligible, $run)]
                : $eligible
        );
        $kind = $extraKind;
        if ($node['type'] === 'choice') {
            $kind = ['process_options' => $node['config']['options']];
        }
        if ($node['type'] === 'designate') {
            // The candidates are the choices, not the people who choose (recette 08/12: the task went to them all).
            $among = $this->people($node['config']['among'], $folder, $launcher, $roles);
            $missingCandidates = $this->missingAccess($node['config']['among'], $folder, $launcher, $roles);
            if ($among === []) {
                if ($missingCandidates !== []) {
                    throw new ProcessAccessException($missingCandidates);
                }
                throw new RuntimeException('no_one');
            }
            $missing = self::mergeMissingAccess($missing, $missingCandidates);
            $kind = ['process_candidates' => array_map(
                static fn (UserEntity $person): array => [
                    'id' => (string) $person->getId(), 'name' => self::name($person),
                ],
                $among,
            )];
        }
        // « Share out » (11/11): the people a task may be handed to, « among » or anyone who works on the folder.
        if ($node['type'] === 'share') {
            $among = (array) ($node['config']['among'] ?? []);
            $offered = $among === []
                ? $this->assignees->candidates($folder)
                : $this->people($among, $folder, $launcher, $roles);
            $missingCandidates = $among === [] ? [] : $this->missingAccess($among, $folder, $launcher, $roles);
            if ($offered === []) {
                if ($missingCandidates !== []) {
                    throw new ProcessAccessException($missingCandidates);
                }
                throw new RuntimeException('no_one');
            }
            $missing = self::mergeMissingAccess($missing, $missingCandidates);
            $kind = ['process_candidates' => array_map(
                static fn (UserEntity $person): array => [
                    'id' => (string) $person->getId(), 'name' => self::name($person),
                ],
                $offered,
            )];
        }
        // The mail an Agent step of this run prepared (lot 2, 15/11): shown in the approval, corrected and sent from it.
        if ($node['type'] === 'approval' && empty($node['config']['action']) && ($mail = $this->preparedMail($run)) !== null) {
            $kind = ['process_mail' => $mail];
        }
        if ($node['type'] === 'ask') {
            $kind = ['process_questions' => array_values((array) ($node['config']['questions'] ?? []))];
        }
        $extra = (isset($kind['process_candidates']) ? ['candidates' => $kind['process_candidates']] : [])
            + (isset($kind['process_mail']) ? ['has_mail' => true] : [])
            + ($missing !== [] ? ['missing_access' => $missing] : []);
        // Several people named (07/11): a task for each. A task waits for all of them; a choice or a
        // designation takes the first answer and closes the others.
        if ($people !== []) {
            $taskIds = array_map(
                fn (UserEntity $person): string => (string) $this
                    ->giveTask($run, $node, $folder, $launcher, $person, $kind)
                    ->getId(),
                $people,
            );

            return [
                'task_id' => $taskIds[0], 'task_ids' => $taskIds,
                'assignee' => (string) $people[0]->getId(), 'assignees' => self::ids($people),
                'assignee_name' => implode(', ', array_map(self::name(...), $people)),
            ] + $extra;
        }
        $task = $this->giveTask($run, $node, $folder, $launcher, $assigned, $kind);

        return [
            'task_id' => (string) $task->getId(),
            'assignee' => (string) $assigned[0]->getId(),
            'assignees' => self::ids($assigned),
            'assignee_name' => implode(', ', array_map(self::name(...), $assigned)),
        ] + $extra;
    }

    /**
     * Picks one holder among a position's holders: the one with the fewest prior steps in this run,
     * preserving workspace order on ties rather than always picking index 0.
     *
     * @param non-empty-list<UserEntity> $people
     */
    private static function pickBalanced(array $people, array $run): UserEntity
    {
        $counts = [];
        foreach ($people as $person) {
            $counts[(string) $person->getId()] = 0;
        }
        foreach ((array) ($run['payload']['steps'] ?? []) as $step) {
            $stepIds = (array) ($step['assignees'] ?? array_filter([$step['assignee'] ?? null]));
            foreach ($stepIds as $id) {
                if (array_key_exists((string) $id, $counts)) {
                    ++$counts[(string) $id];
                }
            }
        }
        $best = $people[0];
        $bestCount = $counts[(string) $best->getId()];
        foreach (array_slice($people, 1) as $person) {
            $count = $counts[(string) $person->getId()];
            if ($count < $bestCount) {
                $best = $person;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /**
     * Everyone behind several « who »: each name must reach someone, so that a person who cannot see the
     * folder blocks the step rather than drops silently.
     *
     * @return non-empty-list<UserEntity>
     */
    private function everyone(
        array $run,
        array $node,
        array $whos,
        WorkFolderEntity $folder,
        UserEntity $launcher,
    ): array {
        $roles = (array) ($run['payload']['roles'] ?? []);
        $banned = self::ids($this->forbidden($run, $node, $folder, $launcher));
        foreach ($whos as $who) {
            if ($this->people([$who], $folder, $launcher, $roles) === []) {
                $missing = $this->missingAccess([$who], $folder, $launcher, $roles, $banned);
                if ($missing !== []) {
                    throw new ProcessAccessException($missing);
                }
                throw new RuntimeException('no_one');
            }
        }

        return $this->allowed($run, $node, $whos, $folder, $launcher);
    }

    /**
     * An approval by several people (06/11): a task for each at once, or for the first of a chain.
     * The step keeps every task given and, for a chain, the people still to come.
     */
    private function approvals(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $whos = [$node['config']['who'], ...$node['config']['others']];
        $roles = (array) ($run['payload']['roles'] ?? []);
        $banned = self::ids($this->forbidden($run, $node, $folder, $launcher));
        $people = $this->everyone($run, $node, $whos, $folder, $launcher);
        $missing = $this->missingAccess($whos, $folder, $launcher, $roles, $banned);
        $given = $node['config']['mode'] === 'chain' ? [$people[0]] : $people;
        $taskIds = [];
        foreach ($given as $person) {
            $taskIds[] = (string) $this->giveTask($run, $node, $folder, $launcher, $person)->getId();
        }

        return [
            'task_id' => $taskIds[0], 'task_ids' => $taskIds,
            'assignee' => (string) $given[0]->getId(), 'assignees' => self::ids($given),
            'assignee_name' => implode(', ', array_map(self::name(...), $given)),
            'queue' => self::ids(array_slice($people, count($given))),
        ] + ($missing !== [] ? ['missing_access' => $missing] : []);
    }

    /**
     * « Action » (08/12): runs at once, or first asks whoever launched when the block or their own setting for
     * that action says so. Its fields are kept filled, for the run that follows the approval.
     */
    private function act(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $actions = $this->actions ?? throw new RuntimeException('action_unavailable');
        $found = $actions->find($node['config']['tool'], $folder->getWorkspace(), $launcher);
        $arguments = $this->sendable($run, $node, $found, $launcher);
        if (empty($node['config']['approve']) && !$found['asks']) {
            return $this->ran($run, $node, $found, $arguments, $folder, $launcher);
        }

        return $this->askBefore($run, $node, $found, $arguments, $folder, $launcher);
    }

    /**
     * What an action sends, checked before anyone is asked and before anything leaves (28/12).
     *
     * @return array<string,string>
     */
    private function sendable(array $run, array $node, array $found, UserEntity $launcher): array
    {
        try {
            // From the block as it was drawn: a value received is data, never a template.
            $arguments = ProcessValues::fields($run['payload']['nodes'][$node['id']] ?? $node, $run['payload']);
            ProcessActions::ready($found, $arguments);
        } catch (ProcessActionException $stop) {
            $stop = $stop->from(
                ProcessValues::origin(
                    $run['payload']['nodes'][$node['id']] ?? $node,
                    $run['payload'],
                    $stop->about['field'] ?? '',
                ),
            );
            throw $stop->told($this->notices->within($launcher, $stop->sentence(...)));
        }

        return $arguments;
    }

    private function askBefore(
        array $run,
        array $node,
        array $found,
        array $arguments,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        string $again = '',
    ): array {
        $details = array_values(array_filter([
            $again,
            ...self::actionDetails($arguments, fn (string $id): ?string => $this->documentName($id, $folder)),
        ]));
        // The application by its name only (08/12): « OUTLOOK_CREATE_DRAFT » said nothing to the person asked.
        $app = explode(' · ', (string) $found['label'])[0];
        $asked = ['type' => 'approval', 'label' => __('Allow: :label (:action)', [':label' => $node['label'], ':action' => $app]),
            'config' => ['who' => ['type' => 'launcher', 'id' => null], 'mode' => 'one', 'others' => [], 'due_days' => 0, 'action' => true,
                'message' => implode("\n", $details)]] + $node;

        return $this->task($run, $asked, $folder, $launcher)
            + [
                'arguments' => $arguments,
                'details' => $details,
                'approved' => $this->fingerprint($found, $arguments, $folder),
            ];
    }

    /** What a person says yes to: this action, from this account, with these values and documents as they stand. */
    private function fingerprint(array $found, array $arguments, WorkFolderEntity $folder): string
    {
        $documents = [];
        array_walk_recursive($arguments, function (mixed $value) use (&$documents, $folder): void {
            preg_match_all('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i', (string) $value, $ids);
            foreach ($ids[0] as $documentId) {
                $documents[$documentId] = $this->documentVersion($documentId, $folder);
            }
        });

        return hash(
            'sha256',
            (string) json_encode([$found['app'], $found['action'], $found['account'], $arguments, $documents]),
        );
    }

    private function documentVersion(string $documentId, WorkFolderEntity $folder): ?int
    {
        try {
            $item = $this->documents->ofId(new Id($documentId));
        } catch (Throwable) {
            return null;
        }

        return (string) $item->getWorkspace()->getId() === (string) $folder->getWorkspace()->getId()
            ? ($item->getUpdatedAt() ?? $item->getCreatedAt())->getTimestamp()
            : null;
    }

    /**
     * Runs the action, once. A call that writes is noted before it leaves and closed once answered (28/12): found
     * again after a cut, it gives back its answer, or says that nobody knows whether it went through.
     *
     * @return array{done_at:int,output:array<string,mixed>,given:list<array<string,mixed>>}
     */
    private function ran(
        array $run,
        array $node,
        array $found,
        array $arguments,
        WorkFolderEntity $folder,
        UserEntity $launcher,
    ): array {
        $turn = (int) ($run['payload']['steps'][$node['id']]['count'] ?? 1);
        $token = bin2hex(random_bytes(8));
        $call = $found['read_only'] ? null : $this->store->create(
            self::CALL,
            (string) $folder->getWorkspace()->getId(),
            (string) $launcher->getId(),
            'process-action:' . $run['id'] . ':' . $node['id'] . ':' . $turn,
            ['action' => $found['label'], 'token' => $token],
            (string) $run['id'],
        );
        if (($call['status'] ?? '') === 'done') {
            return $call['payload']['step'];
        }
        if (($call['status'] ?? '') === 'pending' && $call['payload']['token'] !== $token) {
            throw $this->unsure($found, $launcher);
        }
        try {
            $output = $this->callAction($node, $arguments, $folder->getWorkspace(), $launcher);
        } catch (ProcessActionException $error) {
            if ($call !== null && $error->kind === ProcessActionException::UNCERTAIN) {
                throw $this->unsure($found, $launcher);
            }
            $this->closeCall($call, 'failed');
            throw $error;
        } catch (RuntimeException $error) {
            $this->closeCall($call, 'failed');
            throw $error;
        }
        // Read before the answer is kept small: a deep path into a long one is still read (28/12).
        $step = ['done_at' => ProcessClock::now(), 'given' => self::givenBy($node, $output)];
        $step['output'] = strlen((string) json_encode($output)) > 30000 ? array_filter($output, 'is_scalar') : $output;
        $this->closeCall($call, 'done', ['step' => $step]);

        return $step;
    }

    /**
     * The call itself, once everything is checked: a trial answers in its place.
     *
     * @param array<string,mixed> $node
     * @param array<string,string> $arguments
     * @return array<string,mixed> what the application answered
     */
    protected function callAction(array $node, array $arguments, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $actions = $this->actions ?? throw new RuntimeException('action_unavailable');

        return $actions->run($node['config']['tool'], $arguments, $workspace, $user);
    }

    private function closeCall(?array $call, string $status, array $kept = []): void
    {
        if ($call !== null) {
            $this->store->save(['status' => $status, 'payload' => $kept + $call['payload']] + $call);
        }
    }

    private function unsure(array $found, UserEntity $launcher): ProcessActionException
    {
        $names = [':app' => explode(' · ', (string) $found['label'])[0], ':action' => $found['action']];
        $why = $this->notices->within($launcher, static fn (): string => __(
            ':app did not confirm “:action”: it may have gone through. Look in :app, then try again or skip this step.',
            $names,
        ));

        return new ProcessActionException(ProcessActionException::UNCERTAIN, [], $why);
    }

    /** @return list<array<string,mixed>> the fields of the application's answer this block hands on */
    private static function givenBy(array $node, array $output): array
    {
        $kept = [];
        foreach ((array) ($node['config']['gives'] ?? []) as $one) {
            $value = ProcessActions::at($output, (string) $one['path']);
            if ($value !== null) {
                $kept[] = ['label' => $one['label'], 'type' => 'text'] + ProcessValues::kept($value);
            }
        }

        return $kept;
    }

    /** The next person of a chain approval, once the one before said yes; an approved action, run. */
    public function passOn(array $run, array $node, array $step, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        if ($node['type'] === 'action') {
            $actions = $this->actions ?? throw new RuntimeException('action_unavailable');
            // Rights, account and values as they stand now (28/12): another content asks for another yes.
            $found = $actions->find($node['config']['tool'], $folder->getWorkspace(), $launcher);
            $arguments = $this->sendable($run, $node, $found, $launcher);
            $same = ($step['approved'] ?? null) === $this->fingerprint($found, $arguments, $folder)
                // Asked before the 28/12: only the values were kept.
                || (!isset($step['approved']) && ($step['arguments'] ?? null) === $arguments);

            return $same
                ? $this->ran($run, $node, $found, $arguments, $folder, $launcher)
                : $this->askBefore($run, $node, $found, $arguments, $folder, $launcher, $this->notices->within(
                    $launcher,
                    static fn (): string => __('This changed since you said yes: check it again.'),
                ));
        }
        $queue = $step['queue'];
        $person = $this->person(['type' => 'user', 'id' => array_shift($queue)], $folder, $launcher);
        $taskId = (string) $this->giveTask($run, $node, $folder, $launcher, $person)->getId();

        return [
            'task_id' => $taskId, 'task_ids' => [...$step['task_ids'], $taskId], 'queue' => $queue,
            'assignee' => (string) $person->getId(), 'assignees' => [(string) $person->getId()],
            'assignee_name' => self::name($person),
        ];
    }

    /**
     * The people behind these « who » that the block does not forbid (06/11). Someone must be left:
     * « forbidden » when all of them are, « no_one » when nobody holds the position or sees the folder.
     *
     * @return non-empty-list<UserEntity>
     */
    private function allowed(
        array $run,
        array $node,
        array $whos,
        WorkFolderEntity $folder,
        UserEntity $launcher,
    ): array {
        $roles = (array) ($run['payload']['roles'] ?? []);
        $people = $this->people($whos, $folder, $launcher, $roles);
        $banned = self::ids($this->forbidden($run, $node, $folder, $launcher));
        if ($people === []) {
            $missing = $this->missingAccess($whos, $folder, $launcher, $roles, $banned);
            if ($missing !== []) {
                throw new ProcessAccessException($missing);
            }
            throw new RuntimeException('no_one');
        }
        $people = array_values(array_filter(
            $people,
            static fn (UserEntity $person): bool => !in_array((string) $person->getId(), $banned, true),
        ));

        return $people !== [] ? $people : throw new RuntimeException('forbidden');
    }

    /** @return list<UserEntity> */
    private function forbidden(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $whos = (array) ($node['config']['forbidden'] ?? []);

        return $whos === [] ? [] : $this->people($whos, $folder, $launcher, (array) ($run['payload']['roles'] ?? []));
    }

    /**
     * While a step waits (06/11): a reminder every « remind_days » to the people it waits for (or to
     * « remind_who »), and « late_who » told once its due date has passed. Returns what the step keeps.
     */
    public function followUp(
        array $run,
        array $node,
        array $step,
        WorkFolderEntity $folder,
        UserEntity $launcher,
    ): array {
        $config = $node['config'];
        $now = ProcessClock::now();
        $started = (int) ($step['started_at'] ?? $now);
        $process = (string) $run['payload']['name'];
        $label = $node['label'] !== '' ? $node['label'] : $process;
        $kept = [];
        $sent = (int) ($step['reminders'] ?? 0);
        $next = self::nextReminder($run, $node, $step + ['started_at' => $started]);
        if ($next !== null && $now >= $next) {
            $this->tellAll($run, self::reminded($config, $step), $folder, $launcher, static fn (): string => __(
                'Reminder: “:step” of the process “:name” is still waiting.',
                [':step' => $label, ':name' => $process],
            ));
            $kept['reminded_at'] = $now;
            $kept['reminders'] = $sent + 1;
        }
        $due = (int) ($config['due_days'] ?? 0);
        $falls = self::dueAt($started, $due, self::countsWorkingDays($run));
        if (isset($config['late_who']) && $due > 0 && !isset($step['late_told']) && $now >= $falls) {
            $this->tellAll($run, [$config['late_who']], $folder, $launcher, static fn (): string => __(
                '“:step” of the process “:name” is late.',
                [':step' => $label, ':name' => $process],
            ));
            $kept['late_told'] = $now;
        }

        return $kept;
    }

    /**
     * « Document » from an Editor model (08/11): the document made in the folder from the model, for the task
     * to open. A model no longer there leaves the task alone.
     */
    private function drafted(array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $wanted = mb_strtolower(trim((string) $node['config']['template']));
        foreach ($this->documentTemplates?->all() ?? [] as $template) {
            if ($wanted !== mb_strtolower($template['key']) && $wanted !== mb_strtolower($template['title'])) {
                continue;
            }
            $formatter = new EditorDocumentFormatter();
            $value = $formatter->normalizeEditorValue(['blocks' => $template['blocks']]);
            $title = $node['label'] !== '' ? $node['label'] : $template['title'];
            $document = new DocumentEntity($folder->getWorkspace(), $launcher, new Model(null), new Title($title));
            $document->setContent(new Content($formatter->editorValueToMarkdown($value)));
            $document->setEditorValue($value);
            $document->setWorkFolder($folder)->addMeta('work_folder_name', $folder->getName());
            $this->documents->add($document);
            $this->entityManager->flush();

            return ['document_id' => (string) $document->getId()];
        }

        return [];
    }

    /** When a meeting is planned (08/11): so many days from today, at its hour. */
    public static function meetAt(array $meet): int
    {
        $when = 'today +' . (int) $meet['days'] . ' days ' . (int) $meet['hour'] . ':00';

        return (int) strtotime($when, ProcessClock::now());
    }

    /** A phase late (08/11): its « late_who » told, once. */
    public function phaseLate(array $run, array $phase, WorkFolderEntity $folder, UserEntity $launcher): void
    {
        $this->tellAll($run, [$phase['late_who']], $folder, $launcher, static fn (): string => __(
            'The phase “:phase” of the process “:name” is late.',
            [':phase' => $phase['name'], ':name' => (string) $run['payload']['name']],
        ));
    }

    /** Who a reminder goes to: « remind_who », else the people the step waits for, else whoever launched. */
    private static function reminded(array $config, array $step): array
    {
        if (isset($config['remind_who'])) {
            return [$config['remind_who']];
        }
        $waiting = (array) ($step['assignees'] ?? array_filter([$step['assignee'] ?? null]));

        return $waiting === [] ? [['type' => 'launcher']] : array_map(
            static fn (string $userId): array => ['type' => 'user', 'id' => $userId],
            $waiting,
        );
    }

    /** @param callable():string $line */
    private function tellAll(
        array $run,
        array $whos,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        callable $line,
    ): void {
        foreach ($this->people($whos, $folder, $launcher, (array) ($run['payload']['roles'] ?? [])) as $person) {
            $this->tell($person, $folder, $line);
        }
    }

    /** @param list<UserEntity> $people */
    private static function ids(array $people): array
    {
        return array_map(static fn (UserEntity $person): string => (string) $person->getId(), $people);
    }

    /**
     * The report of the Agent step that ran just before, for the person who goes on from it (recette 11/12: asked
     * « is the brief complete? », they had no way to read what the Agent had found). None once a person has acted since.
     *
     * @return array{process_report_id?: string}
     */
    public function reportBefore(array $run): array
    {
        $steps = (array) ($run['payload']['steps'] ?? []);
        foreach (array_reverse((array) ($run['payload']['history'] ?? [])) as $entry) {
            $step = (array) ($steps[(string) ($entry['node'] ?? '')] ?? []);
            if (isset($step['task_id']) || isset($step['task_ids'])) {
                return [];
            }
            if (($entry['port'] ?? '') !== 'next' || (string) ($step['mission_id'] ?? '') === '') {
                continue;
            }
            // Its written answer, not a file it rendered; the last one when it answered more than once.
            $report = [];
            foreach ($this->store->all('artifact', (string) $run['workspace_id'], (string) $step['mission_id']) as $artifact) {
                if (isset($artifact['payload']['document_id']) && !isset($artifact['payload']['file_id'])) {
                    $report = ['process_report_id' => (string) $artifact['payload']['document_id']];
                }
            }

            return $report;
        }

        return [];
    }

    /**
     * What the run has produced so far, the latest first (audit 22/12: a quote was approved, a mail sent and
     * deliverables checked without seeing any): its Agents' reports and files, the documents of its steps.
     *
     * @return list<array{id: string, title: string}>
     */
    public function documentsSoFar(array $run): array
    {
        $steps = (array) ($run['payload']['steps'] ?? []);
        $found = [];
        foreach (array_reverse((array) ($run['payload']['history'] ?? [])) as $entry) {
            $step = (array) ($steps[(string) ($entry['node'] ?? '')] ?? []);
            $ids = array_filter([(string) ($step['document_id'] ?? '')]);
            if ((string) ($step['mission_id'] ?? '') !== '') {
                $workspaceId = (string) $run['workspace_id'];
                foreach ($this->store->all('artifact', $workspaceId, (string) $step['mission_id']) as $artifact) {
                    $ids[] = (string) ($artifact['payload']['document_id'] ?? '');
                }
            }
            foreach (array_unique(array_filter($ids)) as $id) {
                $document = isset($found[$id]) || count($found) >= 8 ? null : $this->document($id);
                if ($document !== null) {
                    $title = trim((string) ($document->getTitle()->value ?? ''));
                    $found[$id] = ['id' => $id, 'title' => $title !== '' ? $title : __('Document')];
                }
            }
        }

        return array_values($found);
    }

    /**
     * Reads the written report document & deliverables of a completed Agent mission
     * (id, title, agent_name, excerpt, colleague summary, deliverables list) so the Agent
     * can speak directly inside the Chat conversation with its Claude-style Artifact card.
     *
     * @return array{
     *     id: string,
     *     title: string,
     *     agent_name: string,
     *     excerpt: string,
     *     summary: string,
     *     deliverables: list<array{id: string, title: string, subtitle: string, href: string}>
     * }|null
     */
    public function missionReport(string $workspaceId, string $missionId, ?UserEntity $reader = null): ?array
    {
        if ($workspaceId === '' || $missionId === '') {
            return null;
        }
        $tr = fn (string $key): string => $reader !== null
            ? $this->localized($reader, static fn (): string => __($key))
            : __($key);

        $docId = '';
        $extraDeliverables = [];
        foreach ($this->store->all('artifact', $workspaceId, $missionId) as $artifact) {
            $payload = (array) ($artifact['payload'] ?? []);
            $artifactDocId = (string) ($payload['document_id'] ?? '');
            if ($artifactDocId === '') {
                continue;
            }
            if (!isset($payload['file_id'])) {
                $docId = $artifactDocId;
            } else {
                $name = trim((string) ($payload['path'] ?? ''));
                $extraDeliverables[$artifactDocId] = [
                    'id' => $artifactDocId,
                    'title' => $name !== '' ? $name : $tr('Document'),
                    'subtitle' => $tr('Deliverable'),
                    'href' => '/app/editor/' . $artifactDocId,
                ];
            }
        }
        if ($docId === '') {
            return null;
        }
        try {
            $doc = $this->documents->ofId(new Id($docId));
        } catch (Throwable) {
            return null;
        }
        $agentName = '';
        try {
            $mission = $this->store->get($missionId, $workspaceId);
            $agentName = trim((string) ($mission['payload']['configuration']['agent_label'] ?? ''));
        } catch (Throwable) {
        }

        $title = trim((string) ($doc->getTitle()->value ?? ''));
        $raw = trim((string) ($doc->getContent()->value ?? ''));
        $plain = self::cleanReportMarkdown($raw);
        $excerpt = self::truncateAtWord($plain, 520);
        $summary = self::extractColleagueSummary($raw, $plain);

        $resolvedTitle = $title !== '' ? $title : $tr('Report');
        $deliverables = [[
            'id' => $docId,
            'title' => $resolvedTitle,
            'subtitle' => $tr('Report'),
            'href' => '/app/editor/' . $docId,
            'excerpt' => self::truncateAtWord($plain, 160),
        ]];
        foreach ($extraDeliverables as $extraId => $card) {
            if ($extraId !== $docId) {
                $deliverables[] = $card;
            }
        }

        return [
            'id' => $docId,
            'title' => $resolvedTitle,
            'agent_name' => $agentName !== '' ? $agentName : $resolvedTitle,
            'excerpt' => $excerpt,
            'summary' => $summary,
            'deliverables' => $deliverables,
        ];
    }

    /** Human-friendly name of the Agent running a process step (for WhatsApp speaker identity). */
    public function agentNameFor(array $node, array $step, string $workspaceId): string
    {
        $missionId = (string) ($step['mission_id'] ?? '');
        if ($workspaceId !== '' && $missionId !== '') {
            try {
                $mission = $this->store->get($missionId, $workspaceId);
                $label = trim((string) ($mission['payload']['configuration']['agent_label'] ?? ''));
                if ($label !== '') {
                    return $label;
                }
            } catch (Throwable) {
            }
        }
        $configured = trim((string) ($node['config']['agent_label'] ?? $node['config']['agent_name'] ?? ''));
        if ($configured !== '') {
            return $configured;
        }

        return trim((string) ($node['label'] ?? '')) ?: __('Agent');
    }

    private static function cleanReportMarkdown(string $raw): string
    {
        $plain = preg_replace('/^#{1,6}\s*/mu', '', $raw) ?? $raw;
        $plain = preg_replace('/\*\*([^*]+)\*\*/u', '$1', $plain) ?? $plain;
        $plain = preg_replace('/\n{3,}/u', "\n\n", $plain) ?? $plain;

        return trim($plain);
    }

    private static function truncateAtWord(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        $slice = mb_substr($text, 0, $limit);
        // Prefer ending cleanly at a sentence boundary or word boundary, never mid-word.
        if (preg_match('/^(.{120,}[.!?])\s/su', $slice, $m) === 1) {
            return trim($m[1]);
        }
        $clean = preg_replace('/\s+\S*$/u', '', rtrim($slice)) ?? rtrim($slice);

        return rtrim($clean, " \t\n\r,;:·-") . '…';
    }

    /**
     * Picks the most useful colleague-style summary from an Agent report:
     * prefers an explicit verdict/conclusion section (## 5. Avis, 5. Avis, Conclusion,
     * Synthèse, Verdict, Recommandation) when present, otherwise skips meta-boilerplate intro lines.
     */
    private static function extractColleagueSummary(string $raw, string $plain): string
    {
        if ($raw === '') {
            return '';
        }
        if (preg_match(
            '/(?:^|\n)(?:#{1,4}\s*)?(?:\*\*)?(?:\d+\.\s*)?(?:Avis|Conclusion|Synthèse|Recommandation|Verdict|Summary|Recommendation)\b[^\n]*\n+(.*?)(?=\n(?:#{1,4}\s|\d+\.\s)|\z)/isu',
            $raw,
            $match,
        ) === 1) {
            $section = self::cleanReportMarkdown($match[1]);
            if ($section !== '') {
                return self::truncateAtWord($section, 650);
            }
        }

        $paragraphs = array_values(array_filter(
            array_map('trim', preg_split('/\n{2,}/u', $plain) ?: []),
            static fn (string $p): bool => $p !== '',
        ));
        if (count($paragraphs) > 1 && preg_match('/^(?:Voici le compte rendu|Ce compte rendu|Here is the report)/iu', $paragraphs[0]) === 1) {
            array_shift($paragraphs);
        }
        $joined = implode("\n\n", array_slice($paragraphs, 0, 2));

        return self::truncateAtWord($joined, 560);
    }

    /**
     * Full details (id, title, excerpt) of the Agent report produced immediately before the current step.
     *
     * @return array{id: string, title: string, agent_name: string, excerpt: string, summary: string, deliverables: list<array{id: string, title: string, subtitle: string, href: string}>}|null
     */
    public function reportDetailsBefore(array $run, ?UserEntity $reader = null): ?array
    {
        $steps = (array) ($run['payload']['steps'] ?? []);
        foreach (array_reverse((array) ($run['payload']['history'] ?? [])) as $entry) {
            $step = (array) ($steps[(string) ($entry['node'] ?? '')] ?? []);
            if (isset($step['task_id']) || isset($step['task_ids'])) {
                return null;
            }
            $missionId = (string) ($step['mission_id'] ?? '');
            if (($entry['port'] ?? '') !== 'next' || $missionId === '') {
                continue;
            }

            return $this->missionReport((string) ($run['workspace_id'] ?? ''), $missionId, $reader);
        }

        return null;
    }

    /**
     * Warm, colleague-style thread handoff message for a human step: explains what is expected
     * for the project and the unambiguous Definition of Done (what comes next).
     */
    public function buildThreadHandoffText(
        array $run,
        array $node,
        WorkFolderEntity $folder,
        UserEntity $reader,
    ): string {
        $payload = (array) ($run['payload'] ?? []);
        $answers = (array) ($payload['answers'] ?? []);
        $filledNode = self::filled($node, $answers);
        $stepLabel = trim((string) ($filledNode['label'] ?? ''));
        $explicit = trim((string) ($filledNode['config']['message'] ?? $filledNode['config']['description'] ?? ''));
        $nextLabel = $this->nextStepLabel($run, (string) ($node['id'] ?? ''));

        return $this->notices->within($reader, static function () use ($explicit, $stepLabel, $folder, $nextLabel): string {
            if ($explicit !== '') {
                $body = rtrim($explicit, ". \t\n\r") . '.';
                if ($nextLabel !== '') {
                    return __('Next step for :project: **:step**. :expected Once done, mark the task as done to move on to “:next”.', [
                        ':project' => $folder->getName(),
                        ':step' => $stepLabel,
                        ':expected' => $body,
                        ':next' => $nextLabel,
                    ]);
                }

                return __('Next step for :project: **:step**. :expected Once done, mark the task as done to close this step.', [
                    ':project' => $folder->getName(),
                    ':step' => $stepLabel,
                    ':expected' => $body,
                ]);
            }

            if ($nextLabel !== '') {
                return __('Moving on to **:step** for :project — open the task for the details, then mark it done when ready to move on to “:next”.', [
                    ':step' => $stepLabel,
                    ':project' => $folder->getName(),
                    ':next' => $nextLabel,
                ]);
            }

            return __('Moving on to **:step** for :project — open the task for the details, then mark it done once completed.', [
                ':step' => $stepLabel,
                ':project' => $folder->getName(),
            ]);
        });
    }

    /** Concise WhatsApp timeline line for an automatic silent step (folder creation, check, etc.). */
    public function autoStepTimelineSummary(array $node, array $step, string $port, UserEntity $reader): ?string
    {
        $type = (string) ($node['type'] ?? '');
        $label = trim((string) ($node['label'] ?? ''));
        if ($label === '' || !in_array($type, ['folder', 'if', 'check', 'move', 'notify', 'action'], true)) {
            return null;
        }

        $line = trim($this->notices->within($reader, static function () use ($type, $label, $step, $port): string {
            if ($type === 'folder') {
                $subs = array_values(array_filter((array) ($step['made'] ?? []), 'is_string'));
                $said = $subs === [] ? $label : __(':step · :count subfolders created', [
                    ':step' => $label,
                    ':count' => count($subs),
                ]);
                // A folder put in a team opens to its people: whoever reads the thread is told (audit 22/12).
                $gained = (int) ($step['gained'] ?? 0);

                $team = [':team' => (string) ($step['team'] ?? '')];

                return $gained === 0 ? $said : $said . ' · ' . (!empty($step['gained_all'])
                    ? __('Put in :team: the whole workspace gains access', $team)
                    : __('Put in :team: :count people of this team gain access', $team + [':count' => $gained]));
            }
            if (in_array($type, ['if', 'check'], true)) {
                $cleanLabel = trim((string) preg_replace('/\{([^{}\n]{1,60})\}/u', '$1', $label));
                $verdict = $port === 'yes' ? p__('process', 'Yes') : ($port === 'no' ? p__('process', 'No') : '');

                if ($verdict === '') {
                    return $cleanLabel;
                }
                // « Brief reçu = oui · Non » read as a contradiction (essai 16/12):
                // the condition as a question, then its answer.
                $question = trim((string) preg_replace('/\s*=\s*(oui|yes|vrai|true)\s*$/iu', '', $cleanLabel));

                return rtrim($question, ' ?') . ' ? → ' . $verdict;
            }
            if (in_array($type, ['move', 'notify', 'action'], true)) {
                return $label;
            }

            return '';
        }));

        return $line !== '' ? $line : null;
    }

    /**
     * How a finished step ended, for who tells it (audit 22/12: a step ticked in one click was told as a quote sent and
     * read): « ticked » when a person only marked it as done, « answered » when they gave an answer or a decision,
     * « mail_sent » when Portia sent the mail, « filed » when a document is there, « done_by_portia » for the rest.
     */
    public function ending(array $node, array $step): string
    {
        $type = (string) ($node['type'] ?? '');
        if ($type === 'approval' && !empty($step['has_mail'])) {
            try {
                $task = $this->tasks->ofId(new Id((string) ($step['task_id'] ?? '')));
                $sent = !empty(((array) $task->getMetadata())['process_mail_sent']);
            } catch (Throwable) {
                $sent = false;
            }

            return $sent ? 'mail_sent' : 'ticked';
        }

        return match (true) {
            !empty($step['skipped']) => 'skipped',
            in_array($type, ['approval', 'choice', 'designate', 'client', 'ask'], true) => 'answered',
            $type === 'document' && !empty($step['document_id']) => 'filed',
            in_array($type, ['task', 'meeting', 'document', 'present', 'share'], true) => 'ticked',
            default => 'done_by_portia',
        };
    }

    public function nextStepLabel(array $run, string $nodeId): string
    {
        $payload = (array) ($run['payload'] ?? []);
        $answers = (array) ($payload['answers'] ?? []);
        $nodes = (array) ($payload['nodes'] ?? []);
        foreach ((array) ($payload['edges'] ?? []) as $edge) {
            if (!is_array($edge) || (string) ($edge['from'] ?? '') !== $nodeId) {
                continue;
            }
            $targetRaw = $nodes[(string) ($edge['to'] ?? '')] ?? null;
            if (!is_array($targetRaw) || in_array((string) ($targetRaw['type'] ?? ''), ['start', 'end'], true)) {
                continue;
            }
            $target = self::filled($targetRaw, $answers);
            $label = trim((string) ($target['label'] ?? ''));
            if ($label !== '') {
                return $label;
            }
        }

        return '';
    }

    /** @param UserEntity|non-empty-list<UserEntity> $assignee */
    private function giveTask(
        array $run,
        array $node,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        UserEntity|array $assignee,
        array $kind = [],
    ): WorkFolderTaskEntity {
        $assigned = is_array($assignee) ? $assignee : [$assignee];
        $title = $node['label'] !== '' ? $node['label'] : $run['payload']['name'];
        $document = new DocumentEntity($folder->getWorkspace(), $launcher, new Model(null), new Title($title));
        $document->setContent(new Content(''));
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setWorkFolder($folder);
        $task = new WorkFolderTaskEntity($folder, $title, $document, $launcher);
        // The message to send (11/11) is the task's note: read, copied, changed in its card.
        // An approved action (08/12) shows what it will send, so that nobody approves it blind.
        if (($node['config']['action'] ?? false) === true && ($node['config']['message'] ?? '') !== '') {
            $task->setDescription((string) $node['config']['message']);
        } elseif ($node['type'] === 'task') {
            $brief = $this->buildTaskBrief($run, $node, $folder, $assigned[0] ?? $launcher);
            if ($brief !== '') {
                $task->setDescription($brief);
                $document->setContent(new Content($brief));
            }
        } elseif (in_array($node['type'], ['approval', 'choice', 'client'], true)) {
            $brief = $this->decisionBrief($run, $node, $folder, $assigned[0] ?? $launcher);
            if ($brief !== '') {
                $task->setDescription($brief);
            }
        } elseif (($node['config']['message'] ?? '') !== '') {
            $task->setDescription((string) $node['config']['message']);
        }
        $task->setAssignees($assigned)->setMetadata([
            'process_run' => $run['id'], 'process_node' => $node['id'], 'process_kind' => $node['type'],
            'process_name' => $run['payload']['name'],
        ] + FolderProgress::position($run, (string) $node['id']) + $kind + $this->reportBefore($run)
            + array_filter(['process_documents' => $this->documentsSoFar($run)]));
        if (isset($node['config']['meet'])) {
            // The meeting's date is the task's (08/11).
            $task->setDueAt((new DateTime())->setTimestamp(self::meetAt($node['config']['meet'])));
        } elseif (isset($node['config']['due_on'])) {
            // The day picked by whoever handed the task out (audit 22/12).
            $task->setDueAt((new DateTime())->setTimestamp((int) $node['config']['due_on']));
        } elseif ($node['config']['due_days'] > 0) {
            $falls = self::dueAt(ProcessClock::now(), (int) $node['config']['due_days'], self::countsWorkingDays($run));
            $task->setDueAt((new DateTime())->setTimestamp($falls));
        }
        $document->setExternalId(new ExternalId('work-folder-task:' . (string) $task->getId() . ':document'));
        $document->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_name', $folder->getName())
            ->addMeta('work_folder_task_id', (string) $task->getId());
        $this->documents->add($document);
        $this->tasks->add($task)->flush();
        // Told even when it is the launcher's own task: the process gives it, at its turn (27/10).
        $this->notices->fromProcess($task, (string) $run['payload']['name']);

        return $task;
    }

    /**
     * Builds a concise, unambiguous 3-part brief (What is expected / Done when / Context)
     * so anyone opening a process task — from Chat or from My tasks — immediately knows
     * why it exists, what to do, and the exact Definition of Done to trigger the next step.
     */
    private function buildTaskBrief(
        array $run,
        array $node,
        WorkFolderEntity $folder,
        UserEntity $reader,
    ): string {
        $payload = (array) ($run['payload'] ?? []);
        $answers = ProcessValues::latest(ProcessValues::visible((array) ($payload['answers'] ?? []), $node));
        $filledNode = self::filled($node, $answers);
        $stepLabel = trim((string) ($filledNode['label'] ?? ''));
        $phase = trim((string) ($filledNode['config']['phase'] ?? ''));
        $explicit = trim((string) ($filledNode['config']['message'] ?? $filledNode['config']['description'] ?? ''));

        // Immediate next step label for an unambiguous Definition of Done.
        $nextLabel = '';
        $nodes = (array) ($payload['nodes'] ?? []);
        foreach ((array) ($payload['edges'] ?? []) as $edge) {
            if (!is_array($edge) || (string) ($edge['from'] ?? '') !== (string) ($node['id'] ?? '')) {
                continue;
            }
            $targetRaw = $nodes[(string) ($edge['to'] ?? '')] ?? null;
            if (!is_array($targetRaw) || in_array((string) ($targetRaw['type'] ?? ''), ['start', 'end'], true)) {
                continue;
            }
            $target = self::filled($targetRaw, $answers);
            $nextLabel = trim((string) ($target['label'] ?? ''));
            if ($nextLabel !== '') {
                break;
            }
        }

        $failed = self::failedBefore($payload, (string) ($node['id'] ?? ''));

        return $this->notices->within($reader, static function () use (
            $answers,
            $phase,
            $explicit,
            $stepLabel,
            $folder,
            $nextLabel,
            $failed,
        ): string {
            $contextParts = [$folder->getName()];
            if ($phase !== '') {
                $contextParts[] = $phase;
            }
            $facts = self::answerFacts($answers, $folder->getName());
            $contextParts = array_merge($contextParts, array_slice($facts, 0, 12 - count($contextParts)));

            // One fact a line (essai 16/12: a « · » run was hard to read, and the cap dropped answers).
            $lines = [];
            $bullets = array_map(static fn (string $part): string => '• ' . $part, $contextParts);

            $safeStep = str_replace(['« ', ' »', '«', '»'], ['“', '”', '“', '”'], $stepLabel);
            $expected = $explicit !== ''
                ? $explicit
                : __('Complete “:step” for :project and note any key decisions or information gathered in the folder.', [
                    ':step' => $safeStep !== '' ? $safeStep : $folder->getName(),
                    ':project' => $folder->getName(),
                ]);
            if ($failed !== '') {
                $lines[] = __('Why this task') . ' : ' . $failed;
            }
            $lines[] = __('What is expected') . ' : ' . $expected;

            $cleanNext = trim($nextLabel);
            $doneWhen = $cleanNext !== ''
                ? __('Once completed and noted, click “Mark as done” to automatically move on to: :next.', [':next' => $cleanNext])
                : __('Once completed and noted, click “Mark as done” to close this step of the process.');
            $lines[] = __('Done when') . ' : ' . $doneWhen;
            // Last (audit 22/12): a dozen facts stood before what the person has to do.
            $lines[] = __('Context') . " :\n" . implode("\n", $bullets);

            return implode("\n\n", $lines);
        });
    }

    /** Why the step whose « si échec » leads here could not go on (28/12): whoever takes it up starts from there. */
    private static function failedBefore(array $payload, string $nodeId): string
    {
        foreach ((array) ($payload['edges'] ?? []) as $edge) {
            $step = $payload['steps'][$edge['from'] ?? ''] ?? [];
            $isFailure = ($edge['port'] ?? '') === ProcessTemplates::FAILED
                && ($step['port'] ?? '') === ProcessTemplates::FAILED;
            if ($isFailure && ($edge['to'] ?? '') === $nodeId && !empty($step['reason_detail'])) {
                return '“' . $payload['nodes'][$edge['from']]['label'] . '” — ' . $step['reason_detail'];
            }
        }

        return '';
    }

    /**
     * The run's answers so far, « label : value », in the current locale: what was said at launch and what the
     * steps gave since (an Agent's amount, a margin…).
     *
     * @return list<string>
     */
    private static function answerFacts(array $answers, string $folderName): array
    {
        $facts = [];
        foreach ($answers as $ans) {
            if (!is_array($ans)) {
                continue;
            }
            $val = trim((string) ($ans['value'] ?? ''));
            $lbl = trim((string) ($ans['label'] ?? ''));
            $ansType = (string) ($ans['type'] ?? '');
            if ($val === '' || mb_strtolower($val) === mb_strtolower($folderName)) {
                continue;
            }
            if ($ansType === 'yesno') {
                $val = $val === 'yes' ? __('Yes') : ($val === 'no' ? __('No') : $val);
            } elseif ($ansType === 'date' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $val, $day) === 1) {
                $val = $day[3] . '/' . $day[2] . '/' . $day[1];
            } elseif (preg_match('/^(-?)([1-9]\d{4,})(?:\.(\d+))?$/D', $val, $num) === 1) {
                // Essai 15/12: « Montant HT : 16000000 » read as a code. From 10 000, groups of three (a year, a
                // code « 012 » or a short number stay as typed), the useless « .0 » dropped.
                $decimals = rtrim($num[3] ?? '', '0');
                $val = $num[1] . number_format((float) $num[2], 0, '', "\u{202F}") . ($decimals !== '' ? '.' . $decimals : '');
            } elseif (preg_match('/^-?\d+\.0+$/D', $val) === 1) {
                $val = strstr($val, '.', true);
            }
            $facts[] = $lbl !== '' ? "{$lbl} : {$val}" : $val;
        }

        return $facts;
    }

    /**
     * What a decision step's person reads before deciding (essai 15/12): its note, then the facts the run has
     * gathered, the latest first, so an approval is never given blind.
     */
    private function decisionBrief(array $run, array $node, WorkFolderEntity $folder, UserEntity $reader): string
    {
        $note = trim((string) ($node['config']['message'] ?? ''));
        $answers = ProcessValues::latest(ProcessValues::visible((array) ($run['payload']['answers'] ?? []), $node));

        return $this->notices->within($reader, static function () use ($note, $answers, $folder): string {
            $facts = array_slice(array_reverse(self::answerFacts($answers, $folder->getName())), 0, 12);

            return trim($note . ($facts === [] ? '' : "\n\n" . __('What the process knows') . " :\n- " . implode("\n- ", $facts)));
        });
    }

    /** Translates a handoff line in the reader's language (safe from cron workers too). */
    public function localized(UserEntity $reader, callable $fn): string
    {
        return (string) $this->notices->within($reader, $fn);
    }

    /**
     * Saves a note or brief provided in Chat directly into the process's project folder
     * so a blocked Agent step or awaiting Document step can read it immediately.
     */
    public function saveFolderDocumentEntity(
        WorkFolderEntity $folder,
        UserEntity $author,
        string $title,
        string $content,
    ): DocumentEntity {
        $cleanTitle = mb_substr(trim($title) !== '' ? trim($title) : $folder->getName(), 0, 255);
        $document = new DocumentEntity($folder->getWorkspace(), $author, new Model(null), new Title($cleanTitle));
        $document->setContent(new Content(trim($content)));
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setWorkFolder($folder);
        $document->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_name', $folder->getName());
        $this->documents->add($document);
        $this->tasks->flush();

        return $document;
    }

    /**
     * Saves a note or brief provided in Chat directly into the process's project folder
     * so a blocked Agent step can read it on retry.
     *
     * @return array{id: string, title: string, folder: string}
     */
    public function saveFolderDocument(
        WorkFolderEntity $folder,
        UserEntity $author,
        string $title,
        string $content,
    ): array {
        $document = $this->saveFolderDocumentEntity($folder, $author, $title, $content);

        return [
            'id' => (string) $document->getId(),
            'title' => (string) $document->getTitle()->value,
            'folder' => $folder->getName(),
        ];
    }

    /**
     * An Agent step that lacks something asks (17/11, like Claude Code): each question becomes one task for
     * whoever launched the run, answered in the task's card. A question answered or dropped elsewhere closes it.
     * An action that waits for an approval goes the same way (verrou 1, 07/12): a write to a connected app or a
     * change in Portia, approved or refused in the task's card. Before, it waited with no one told.
     */
    /** @return list<string> the steps whose Agent waits for an answer now (recette 08/12: the tracking said « working ») */
    public function agentQuestions(array $run, WorkFolderEntity $taskFolder, UserEntity $launcher): array
    {
        $workspaceId = (string) $run['workspace_id'];
        $asking = [];
        foreach ((array) ($run['payload']['steps'] ?? []) as $nodeId => $step) {
            $missionId = (string) ($step['mission_id'] ?? '');
            if ($missionId === '') {
                continue;
            }
            try {
                $mission = $this->store->get($missionId, $workspaceId);
            } catch (Throwable) {
                continue;
            }
            foreach ($this->store->all('operation', $workspaceId, $missionId) as $operation) {
                if (($operation['payload']['name'] ?? '') === MissionTools::ELICITATION) {
                    $this->question($mission, $operation, $taskFolder, $launcher, false, (array) $step);
                } elseif (!empty($operation['payload']['fingerprint'])
                    && ($operation['status'] === 'waiting_approval' || $this->store->byKey(self::AGENT_QUESTION, $workspaceId, (string) $operation['id']) !== null)) {
                    $this->question($mission, $operation, $taskFolder, $launcher, true, (array) $step);
                }
                if (in_array($operation['status'], ['waiting_answer', 'waiting_approval'], true)) {
                    $asking[] = (string) $nodeId;
                }
            }
        }

        return array_values(array_unique($asking));
    }

    /** One task per question, whatever the number of passes: the record says which, and a lease keeps two passes apart. */
    private function question(array $mission, array $operation, WorkFolderEntity $folder, UserEntity $launcher, bool $approval = false, array $step = []): void
    {
        $workspaceId = (string) $mission['workspace_id'];
        $open = $operation['status'] === ($approval ? 'waiting_approval' : 'waiting_answer');
        $record = $this->store->byKey(self::AGENT_QUESTION, $workspaceId, (string) $operation['id']);
        if ($record === null && !$open) {
            return;
        }
        $record ??= $this->store->create(self::AGENT_QUESTION, $workspaceId, (string) $mission['owner_id'], (string) $operation['id'], [], (string) $mission['id']);
        if ($record['status'] === 'pending' && $open) {
            $token = $this->store->claim($record['id']);
            if ($token === null) {
                return;
            }
            try {
                $record = $this->store->get($record['id']);
                if ($record['status'] === 'pending') {
                    $record['payload']['task_id'] = (string) $this->questionTask($mission, $operation, $folder, $launcher, $approval, $step)->getId();
                    $record['status'] = 'active';
                    $this->store->save($record);
                }
            } finally {
                $this->store->release($record['id'], $token);
            }

            return;
        }
        if ($record['status'] === 'active' && !$open) {
            // An approval given counts as answered, whether the action already ran or not; a refusal cancels the task.
            self::closeQuestion($this->tasks, $this->store, $record, in_array($operation['status'], $approval ? ['approved', 'done', 'executing', 'reconciliation'] : ['done'], true));
        }
    }

    /** The question's task closes: done once answered, cancelled when the work dropped it. */
    public static function closeQuestion(WorkFolderTaskRepositoryInterface $tasks, MissionStore $store, array $record, bool $answered): void
    {
        try {
            $task = $tasks->ofId(new Id((string) ($record['payload']['task_id'] ?? '')));
            if (!in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                $task->setStatus($answered ? WorkFolderTaskStatus::DONE : WorkFolderTaskStatus::CANCELLED);
                $tasks->add($task)->flush();
            }
        } catch (Throwable $error) {
            error_log('agent question task: ' . $error->getMessage());
        }
        $record['status'] = 'done';
        $store->save($record);
    }

    private function questionTask(array $mission, array $operation, WorkFolderEntity $folder, UserEntity $launcher, bool $approval = false, array $step = []): WorkFolderTaskEntity
    {
        // Questions and approval requests go to the person(s) carrying the Agent step (then mission owner, then launcher).
        $recipients = $this->questionRecipients($mission, $step, $folder, $launcher);
        $person = $recipients[0];
        $agent = trim((string) ($mission['payload']['configuration']['agent_label'] ?? '')) ?: 'Agent';
        $arguments = (array) ($operation['payload']['arguments'] ?? []);
        $asked = static fn (array $one): array => [
            'question' => (string) ($one['question'] ?? ''),
            'options' => array_values(array_filter((array) ($one['options'] ?? []), 'is_string')),
            'multiple' => ($one['multiple'] ?? false) === true,
        ];
        if ($approval) {
            // What the Agent wants to do, in its own words where it gave some, then what it would send.
            $action = self::actionLabel($mission, $operation);
            $arguments = ['question' => $action, 'options' => []];
            $asked = fn (array $one): array => ['question' => $action, 'options' => [], 'multiple' => false,
                'approval' => true, 'details' => self::actionDetails((array) ($operation['payload']['arguments'] ?? []),
                    fn (string $id): ?string => $this->documentName($id, $folder))];
        }
        $title = mb_substr($this->notices->within($person, static fn (): string => $approval
            ? __(':agent asks for your approval: :action', [':agent' => $agent, ':action' => (string) $arguments['question']])
            : __(':agent asks you: :question', [':agent' => $agent, ':question' => (string) ($arguments['question'] ?? '')])), 0, 255);
        $document = new DocumentEntity($folder->getWorkspace(), $person, new Model(null), new Title($title));
        $document->setContent(new Content(''));
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setWorkFolder($folder);
        $task = new WorkFolderTaskEntity($folder, $title, $document, $person);
        $task->setAssignees($recipients)->setMetadata([
            'agent_question' => [
                'mission_id' => (string) $mission['id'], 'operation_id' => (string) $operation['id'],
                'fingerprint' => (string) ($operation['payload']['fingerprint'] ?? ''),
            ] + $asked($arguments) + ['more_questions' => array_map($asked, array_values(array_filter((array) ($arguments['more_questions'] ?? []), 'is_array')))],
            'process_name' => $agent,
        ]);
        $document->setExternalId(new ExternalId('work-folder-task:' . (string) $task->getId() . ':document'));
        $document->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_name', $folder->getName())
            ->addMeta('work_folder_task_id', (string) $task->getId());
        $this->documents->add($document);
        $this->tasks->add($task)->flush();
        $this->notices->question($task, $agent);

        return $task;
    }

    /** @return non-empty-list<UserEntity> */
    private function questionRecipients(array $mission, array $step, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            'strval',
            (array) ($step['assignees'] ?? array_filter([$step['assignee'] ?? null, $step['owner_id'] ?? null])),
        ))));
        $found = [];
        foreach ($ids as $id) {
            try {
                $user = $this->entityManager->find(UserEntity::class, new Id($id));
            } catch (Throwable) {
                continue;
            }
            if ($user instanceof UserEntity && $this->assignees->canBeAssigned($user, $folder)) {
                $found[$id] = $user;
            }
        }
        if ($found !== []) {
            return array_values($found);
        }
        try {
            $ownerId = (string) ($mission['owner_id'] ?? '');
            $owner = $ownerId !== '' ? $this->entityManager->find(UserEntity::class, new Id($ownerId)) : null;
            if ($owner instanceof UserEntity && $this->assignees->canBeAssigned($owner, $folder)) {
                return [$owner];
            }
        } catch (Throwable) {
            // Fall back to launcher below.
        }

        return [$launcher];
    }

    /**
     * What an action waiting for approval does, read by a person (verrou 1, 07/12): the Agent's own sentence for a
     * change in Portia, else the tool's name, « Outlook · Send email » rather than « OUTLOOK_SEND_EMAIL ».
     */
    public static function actionLabel(array $mission, array $operation): string
    {
        return MissionTools::operationLabel($operation, $mission);
    }

    /** A field of an application as a person calls it: the same words as in the Chat (agent-operations.js). */
    private static function fieldLabel(string $key): string
    {
        return match (strtolower($key)) {
            'to', 'to_email', 'recipient_email', 'to_recipients' => p__('label', 'To'),
            'cc', 'cc_emails' => p__('label', 'Cc'),
            'bcc', 'bcc_emails' => p__('label', 'Bcc'),
            'subject' => p__('label', 'Subject'),
            'body', 'message' => p__('label', 'Message'),
            'attachment', 'attachments' => p__('label', 'Attachments'),
            'title' => __('Title'),
            'text' => __('Text'),
            'content', 'markdown' => __('Content'),
            'name' => __('Name'),
            default => str_replace('_', ' ', $key),
        };
    }

    /**
     * What the action would send, a line per field, so the person approves knowingly: at most 8 lines, each cut
     * at 300 characters. A change in Portia shows its body, not its address.
     *
     * @return list<string>
     */
    public static function actionDetails(array $arguments, ?callable $named = null): array
    {
        unset($arguments['what']);
        $lines = [];
        if (isset($arguments['path'], $arguments['method'])) {
            $arguments = is_array($arguments['body'] ?? null) ? $arguments['body'] : [];
        }
        // A document sent (recette 08/12) reads by its name, not as { "portia_document_id": … }.
        $document = static function (mixed $value) use ($named): ?string {
            $value = is_string($value) && is_array($json = json_decode($value, true)) ? $json : $value;
            $id = is_array($value) ? ($value['portia_document_id'] ?? null) : null;

            return is_string($id) ? '« ' . (($named === null ? null : $named($id)) ?: __('a document of the folder')) . ' »' : null;
        };
        // An action in an app (11/12) reads by what it sends, not by its envelope { app, action, arguments }.
        if (isset($arguments['app'], $arguments['action']) && is_array($arguments['arguments'] ?? null)) {
            $arguments = $arguments['arguments'];
        }
        $walk = static function (array $fields, string $path) use (&$walk, &$lines, $document): void {
            foreach ($fields as $key => $value) {
                if ($value === null || $value === '' || $value === [] || in_array($key, ['is_html', 'user_id'], true)) {
                    continue;
                }
                if (count($lines) === 8) {
                    return;
                }
                $value = $document($value) ?? $value;
                if (is_array($value) && array_is_list($value)) {
                    $value = array_map(static fn (mixed $one): mixed => $document($one) ?? $one, $value);
                }
                $label = is_int($key) ? (string) ($key + 1) : self::fieldLabel($key);
                $label = $path === '' ? $label : $path . ' · ' . lcfirst($label);
                // A plain list (recipients…) reads as words, not as code.
                $plainList = is_array($value) && array_is_list($value) && array_filter($value, 'is_scalar') === $value;
                if (is_array($value) && !$plainList) {
                    // A nested field reads « key · sub : value », never as JSON.
                    $walk($value, $label);
                    continue;
                }
                $text = is_array($value) ? implode(', ', $value) : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
                $lines[] = mb_strimwidth($label . ' : ' . trim($text), 0, 300, '…');
            }
        };
        $walk($arguments, '');

        return $lines;
    }

    /** The title of a document of this workspace, or null. */
    private function documentName(string $id, WorkFolderEntity $folder): ?string
    {
        try {
            $item = $this->documents->ofId(new Id($id));
        } catch (Throwable) {
            return null;
        }

        if ((string) $item->getWorkspace()->getId() !== (string) $folder->getWorkspace()->getId()) {
            return null;
        }
        $title = trim((string) $item->getTitle()->value);
        // Named as it leaves: a text written in Portia or a .md / .txt goes as a PDF (MissionFiles::shareable).
        if ($item instanceof DocumentEntity) {
            $text = true;
            foreach ($item->getFiles() as $file) {
                $text = preg_match('/^(md|markdown|txt)$/i', (string) $file->getExtension()) === 1;
            }

            return $text ? (string) preg_replace('/\.(md|markdown|txt)$/i', '', $title) . '.pdf' : $title;
        }

        return $title;
    }

    /**
     * Starts an Agent step owned by the step's responsible person(s), not blindly by the process launcher.
     *
     * @return array<string,mixed>
     */
    private function startAgent(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $owners = $this->agentOwners($run, $node, $folder, $launcher);
        $owner = $owners[0];
        $mission = $this->mission($run, $node, $folder, $owner);

        return [
            'mission_id' => (string) $mission['id'],
            'owner_id' => (string) $owner->getId(),
            'assignee' => (string) $owner->getId(),
            'assignees' => self::ids($owners),
            'assignee_name' => implode(', ', array_map(self::name(...), $owners)),
            // Its applications this person has not connected (28/12): the step shows them.
            'left_out' => MissionContext::leftOut($mission['payload']['configuration'] ?? []),
        ];
    }

    /**
     * Resolves who owns an Agent step: explicit `who` on the block; else the nearest preceding human step's
     * assignee (or designated role for a Designate step); else the nearest following human step's `who`;
     * else the process author (when started alone) or launcher.
     *
     * @return non-empty-list<UserEntity>
     */
    private function agentOwners(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $roles = (array) ($run['payload']['roles'] ?? []);
        if (!empty($node['config']['who'])) {
            $explicit = $this->people([$node['config']['who']], $folder, $launcher, $roles);
            if ($explicit === []) {
                $missing = $this->missingAccess([$node['config']['who']], $folder, $launcher, $roles);
                if ($missing !== []) {
                    throw new ProcessAccessException($missing);
                }
                throw new RuntimeException('no_one');
            }

            return $explicit;
        }
        $nodes = (array) ($run['payload']['nodes'] ?? []);
        $edges = (array) ($run['payload']['edges'] ?? []);
        $steps = (array) ($run['payload']['steps'] ?? []);
        $nodeId = (string) ($node['id'] ?? '');
        $system = ['start', 'folder', 'if', 'wait', 'together', 'each', 'milestone', 'race', 'notify'];

        // 1. Walk backward to the nearest preceding completed human step.
        $queue = [$nodeId];
        $seen = [$nodeId => true];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($edges as $edge) {
                if (($edge['to'] ?? '') !== $cur) {
                    continue;
                }
                $from = (string) ($edge['from'] ?? '');
                if ($from === '' || isset($seen[$from])) {
                    continue;
                }
                $seen[$from] = true;
                $prevNode = $nodes[$from] ?? null;
                $prevStep = $steps[$from] ?? null;
                if (!is_array($prevNode) || !is_array($prevStep)) {
                    continue;
                }
                if (($prevNode['type'] ?? '') === 'designate') {
                    $becomes = (string) ($prevNode['config']['becomes'] ?? '');
                    if ($becomes !== '') {
                        $designated = $this->people([['type' => 'role', 'id' => $becomes]], $folder, $launcher, $roles);
                        if ($designated !== []) {
                            return $designated;
                        }
                    }
                    continue;
                }
                if (!in_array($prevNode['type'] ?? '', $system, true)) {
                    $ids = array_values(array_filter(array_map(
                        'strval',
                        (array) ($prevStep['assignees'] ?? array_filter([$prevStep['assignee'] ?? null])),
                    )));
                    if ($ids !== []) {
                        $whos = array_map(static fn (string $id): array => ['type' => 'user', 'id' => $id], $ids);
                        $found = $this->people($whos, $folder, $launcher, $roles);
                        if ($found !== []) {
                            return $found;
                        }
                    }
                    continue;
                }
                $queue[] = $from;
            }
        }

        // 2. No preceding human step: walk forward to the nearest following human step with a `who`.
        $queue = [$nodeId];
        $seen = [$nodeId => true];
        while ($queue !== []) {
            $cur = array_shift($queue);
            foreach ($edges as $edge) {
                if (($edge['from'] ?? '') !== $cur) {
                    continue;
                }
                $to = (string) ($edge['to'] ?? '');
                if ($to === '' || isset($seen[$to])) {
                    continue;
                }
                $seen[$to] = true;
                $nextNode = $nodes[$to] ?? null;
                if (!is_array($nextNode) || ($nextNode['type'] ?? '') === 'end') {
                    continue;
                }
                if (!in_array($nextNode['type'] ?? '', $system, true) && !empty($nextNode['config']['who'])) {
                    $found = $this->people([$nextNode['config']['who']], $folder, $launcher, $roles);
                    if ($found !== []) {
                        return $found;
                    }
                    continue;
                }
                $queue[] = $to;
            }
        }

        // 3. Fallback: process author (started alone) or launcher.
        $agentsAs = isset($run['payload']['agents_as'])
            ? $this->entityManager->find(UserEntity::class, new Id((string) $run['payload']['agents_as']))
            : null;

        return [$agentsAs ?? $launcher];
    }

    /**
     * Where a step's Agent stands (18/12): « working », « waiting » (its turn ended, it is woken later) or
     * « done » (the run takes the step up at its next round). The card said « working » in all three.
     */
    public function agentState(string $workspaceId, string $missionId): string
    {
        try {
            $mission = $this->store->get($missionId, $workspaceId);
            if (!in_array($mission['status'], ['succeeded', 'failed', 'cancelled'], true)) {
                return 'working';
            }
            $waits = $this->store->list(\AgentWork\Application\MissionWaits::KIND, $workspaceId, $missionId, 1);

            $held = in_array($waits[0]['status'] ?? '', ['active', 'blocked'], true);

            return $mission['status'] === 'succeeded' && $held ? 'waiting' : 'done';
        } catch (Throwable) {
            return 'working';
        }
    }

    /** Whether a step's Agent is at work right now: one that has finished or waits for an answer is not (18/12). */
    public function agentAtWork(WorkspaceEntity $workspace, string $missionId): bool
    {
        try {
            $mission = $this->store->get($missionId, (string) $workspace->getId());

            return in_array($mission['status'], ['queued', 'running'], true);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Stops the Agent of a step whose run is paused (18/12). Best effort: one already finished has nothing to stop.
     *
     * @return bool whether an Agent still at work was told to stop: its step starts again when the run resumes
     */
    public function stopMission(WorkspaceEntity $workspace, string $missionId, UserEntity $actor): bool
    {
        try {
            $mission = $this->store->get($missionId, (string) $workspace->getId());
            if ($this->missions === null || in_array($mission['status'], ['succeeded', 'failed', 'cancelled'], true)) {
                return false;
            }
            $this->missions->command($mission, $workspace, $actor, 'cancel', [], 'process-paused');

            return true;
        } catch (Throwable $error) {
            error_log('process step mission ' . $missionId . ' stop: ' . $error->getMessage());

            return false;
        }
    }

    /** @return array<string, mixed> */
    protected function createAgentMission(WorkspaceEntity $workspace, UserEntity $owner, array $input, string $key): array
    {
        if ($this->missions === null) {
            throw new RuntimeException('agent_unavailable');
        }

        return $this->missions->create($workspace, $owner, $input, $key, 'process');
    }

    /**
     * What was answered and decided before an Agent starts (essai 17/12): it followed its instruction to the letter
     * and wrote « lead to be named » and « idea to come » when both were settled.
     */
    private function whereItStands(array $run, array $current): string
    {
        $nodes = (array) ($run['payload']['nodes'] ?? []);
        $steps = (array) ($run['payload']['steps'] ?? []);
        $lines = [];
        $answers = ProcessValues::visible((array) ($run['payload']['answers'] ?? []), $current);
        foreach (ProcessValues::latest($answers) as $answer) {
            if (trim((string) ($answer['value'] ?? '')) !== '') {
                $lines[] = '- ' . trim((string) ($answer['label'] ?? '')) . ': ' . mb_substr(trim((string) $answer['value']), 0, 300);
            }
        }
        // ponytail: the last 25 steps over; a whole-run summary when processes run longer.
        foreach (array_slice((array) ($run['payload']['history'] ?? []), -25) as $entry) {
            $id = (string) ($entry['node'] ?? '');
            $node = (array) ($nodes[$id] ?? []);
            $port = (string) ($entry['port'] ?? '');
            $said = match ($node['type'] ?? '') {
                'choice' => (string) ($node['config']['options'][(int) substr($port, strlen('option-'))] ?? ''),
                'approval', 'client' => $port === 'yes' ? 'yes' : 'no',
                'designate' => $this->personName((string) ($run['payload']['roles'][mb_strtolower((string) ($node['config']['becomes'] ?? ''))] ?? '')),
                'task', 'document', 'meeting', 'agent' => 'done',
                'present' => trim('presented ' . (string) ($steps[$id]['presented']['date'] ?? '')),
                default => '',
            };
            if ($said !== '') {
                $note = trim((string) ($steps[$id]['answer']['note'] ?? ''));
                $lines[] = '- ' . trim((string) (self::filled($node, (array) ($run['payload']['answers'] ?? []))['label'] ?? '')) . ': ' . $said . ($note !== '' ? ' (' . mb_substr($note, 0, 300) . ')' : '');
            }
        }

        return $lines === [] ? '' : __('Where the project stands now. What is decided here, and in the project\'s most recent documents, wins over anything above that says it is still to come: never ask for it or leave it blank.')
            . "\n" . mb_substr(implode("\n", $lines), 0, 4000);
    }

    private function personName(string $id): string
    {
        try {
            $person = $id !== '' ? $this->entityManager->find(UserEntity::class, new Id($id)) : null;
        } catch (Throwable) {
            $person = null;
        }

        return $person instanceof UserEntity ? self::name($person) : '';
    }

    /** @return array<string,mixed> the work given to the Agent */
    private function mission(array $run, array $node, WorkFolderEntity $folder, UserEntity $owner): array
    {
        $config = $node['config'];
        $input = [
            'agent_id' => $config['agent_id'],
            'prompt' => $config['prompt'],
            'sources' => [['type' => 'work_folder', 'id' => $run['payload']['folder_id']]],
            'notify_email' => false,
            'authorization_mode' => AuthorizationMode::UNATTENDED_DEFAULT,
        ];
        $stands = $this->whereItStands($run, $node);
        if ($stands !== '') {
            $input['prompt'] .= "\n\n" . $stands;
        }
        // What it hands to the blocks after it (verrou 2, 07/12), named in its instruction so it is not forgotten.
        if (($config['gives'] ?? []) !== []) {
            $input['gives'] = $config['gives'];
            $input['prompt'] .= "

" . __('When your work is done, hand these results on with « :action »: :results.', [
                ':action' => MissionTools::RESULTS_LABEL,
                ':results' => implode(', ', array_column($config['gives'], 'label')),
            ]);
        }
        // Without a cap the system sizes the budget, as for a request made in the chat.
        if ($config['credit_cap'] !== null) {
            $input += ['credit_cap' => $config['credit_cap'], 'accept_credit_cap' => true];
        }
        $count = (int) ($run['payload']['steps'][$node['id']]['count'] ?? 1);
        $key = 'process:' . $run['id'] . ':' . $node['id'] . ':' . $count;
        try {
            $mission = $this->createAgentMission($folder->getWorkspace(), $owner, $input, $key);
        } catch (Throwable $error) {
            error_log('process agent: ' . $error->getMessage());
            throw new RuntimeException('agent_failed', 0, $error);
        }

        return $mission;
    }

    private function notify(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $roles = (array) ($run['payload']['roles'] ?? []);
        // Several people (06/11): each is told once.
        $whos = [$node['config']['who'], ...($node['config']['others'] ?? [])];
        $people = $this->people($whos, $folder, $launcher, $roles);
        if ($people === []) {
            $missing = $this->missingAccess($whos, $folder, $launcher, $roles);
            if ($missing !== []) {
                throw new ProcessAccessException($missing);
            }
            throw new RuntimeException('no_one');
        }
        $message = $node['config']['message'] !== '' ? $node['config']['message'] : $node['label'];
        foreach ($people as $person) {
            $this->tell($person, $folder, static fn (): string => $message);
        }

        return ['assignee_name' => implode(', ', array_map(self::name(...), $people))];
    }

    private static function name(UserEntity $person): string
    {
        return trim($person->getFirstName()->value . ' ' . $person->getLastName()->value);
    }

    private function taskOutcome(string $type, string $taskId): ?string
    {
        try {
            $task = $this->tasks->ofId(new Id($taskId));
        } catch (Throwable) {
            return '!task_missing';
        }
        $status = $task->getStatus();
        if ($status !== WorkFolderTaskStatus::DONE && $status !== WorkFolderTaskStatus::CANCELLED) {
            return null;
        }
        $done = $status === WorkFolderTaskStatus::DONE;
        $metadata = $task->getMetadata();

        // A choice is answered by one of its buttons, a designation names a person (05/11):
        // a task closed by hand chose no one.
        return match ($type) {
            'task' => 'next',
            'choice' => $done && is_int($metadata['process_choice'] ?? null)
                ? 'option-' . $metadata['process_choice']
                : '!no_choice',
            'designate' => $done && is_string($metadata['process_designated'] ?? null) ? 'next' : '!no_choice',
            default => $done ? 'yes' : 'no',
        };
    }

    /**
     * A block given to several people (07/11): a task is done once all of theirs are closed; a choice or a
     * designation follows the first answer given, and the tasks still open then close.
     */
    private function eachOutcome(string $type, array $taskIds): ?string
    {
        $answers = [];
        foreach ($taskIds as $taskId) {
            $answers[(string) $taskId] = $this->taskOutcome($type, (string) $taskId);
        }
        $given = array_values(array_filter(
            $answers,
            static fn (?string $answer): bool => $answer === '!task_missing'
                || ($type !== 'task' && $answer !== null && $answer !== '!no_choice'),
        ));
        if ($given === []) {
            return in_array(null, $answers, true) ? null : ($type === 'task' ? 'next' : '!no_choice');
        }
        foreach (array_keys($answers, null, true) as $taskId) {
            $this->tasks->ofId(new Id((string) $taskId))->setStatus(WorkFolderTaskStatus::CANCELLED);
        }
        $this->tasks->flush();

        return $given[0];
    }

    /**
     * The answer of an approval given to several people: « chain » and « all » say no at the first refusal,
     * yes when everyone said yes; « first » takes the first answer. The tasks still open then close.
     * ponytail: « first » reads the tasks in the order given, not by time; the run moves on at each answer,
     * so two answers are seen together only if they come within the same minute by another path.
     */
    private function approvalOutcome(string $mode, array $step): ?string
    {
        try {
            [$closed, $open] = $this->taskStates($step['task_ids']);
        } catch (Throwable) {
            return '!task_missing';
        }
        $port = self::approvalPort($mode, $closed, $open !== [], ($step['queue'] ?? []) === []);
        if ($port === 'yes' || $port === 'no') {
            foreach ($open as $task) {
                $task->setStatus(WorkFolderTaskStatus::CANCELLED);
            }
            $this->tasks->flush();
        }

        return $port;
    }

    /** @param list<WorkFolderTaskStatus> $closed */
    private static function approvalPort(string $mode, array $closed, bool $waiting, bool $last): ?string
    {
        $refused = in_array(WorkFolderTaskStatus::CANCELLED, $closed, true);

        return match ($mode) {
            'chain' => self::chainPort($refused, $waiting, $last),
            'all' => $refused ? 'no' : ($waiting ? null : 'yes'),
            default => $closed === [] ? null : ($closed[0] === WorkFolderTaskStatus::DONE ? 'yes' : 'no'),
        };
    }

    private static function chainPort(bool $refused, bool $waiting, bool $last): ?string
    {
        if ($waiting) {
            return null;
        }
        if ($refused) {
            return 'no';
        }

        return $last ? 'yes' : self::PASS_ON;
    }

    /** @return array{0: list<WorkFolderTaskStatus>, 1: list<WorkFolderTaskEntity>} answers given, tasks open */
    private function taskStates(array $taskIds): array
    {
        $closed = [];
        $open = [];
        foreach ($taskIds as $taskId) {
            $task = $this->tasks->ofId(new Id($taskId));
            $status = $task->getStatus();
            if ($status === WorkFolderTaskStatus::DONE || $status === WorkFolderTaskStatus::CANCELLED) {
                $closed[] = $status;
                continue;
            }
            $open[] = $task;
        }

        return [$closed, $open];
    }

    /**
     * What an Agent step handed on (verrou 2, 07/12), as answers the blocks after it read: {Statut}, « Si ».
     * One it did not hand on is left out, so an answer given before it stays.
     */
    public function handedOn(array $node, array $step, WorkFolderEntity $folder): array
    {
        $gives = (array) ($node['config']['gives'] ?? []);
        // An action hands on fields of the application's answer (08/12).
        if ($node['type'] === 'action') {
            return $step['given'] ?? self::givenBy($node, (array) ($step['output'] ?? []));
        }
        if ($node['type'] !== 'agent' || $gives === [] || (string) ($step['mission_id'] ?? '') === '') {
            return [];
        }
        $operations = $this->store->all('operation', (string) $folder->getWorkspace()->getId(), (string) $step['mission_id']);
        $values = MissionTools::resultsOf($operations);
        $kept = [];
        foreach ($gives as $one) {
            if (isset($values[$one['label']])) {
                $kept[] = $one + ProcessValues::kept($values[$one['label']]);
            }
        }

        return $kept;
    }

    private function missionOutcome(WorkFolderEntity $folder, string $missionId): ?string
    {
        $workspaceId = (string) $folder->getWorkspace()->getId();
        try {
            $mission = $this->store->get($missionId, $workspaceId);
        } catch (Throwable) {
            return '!agent_failed';
        }

        if (MissionTools::reportedFailure($this->store->all('operation', $workspaceId, $missionId), $mission['payload']['attempt_id'] ?? null) !== null) {
            return '!agent_failed';
        }

        if ($mission['status'] === 'succeeded') {
            // An Agent that waits (lot 5 of « Processus par consigne », 14/11) ended its turn, not its work:
            // the step holds until it is woken and ends; a wake-up that failed (its cap reached) stops it.
            $wait = $this->store->list(\AgentWork\Application\MissionWaits::KIND, $workspaceId, $missionId, 1)[0] ?? null;
            if ($wait !== null && in_array($wait['status'], ['active', 'blocked'], true)) {
                return null;
            }
            if ($wait !== null && $wait['status'] === 'failed') {
                return '!agent_failed';
            }
        }

        return match ($mission['status']) {
            'succeeded' => 'next',
            'failed', 'cancelled' => '!agent_failed',
            default => null,
        };
    }

    /**
     * Readable failure information for an Agent step, if its mission stored one (08/12).
     *
     * @return array{detail:?string,repeated:bool}
     */
    public function failureInfo(array $node, array $step, WorkFolderEntity $folder): array
    {
        $missionId = (string) ($step['mission_id'] ?? '');
        if (($node['type'] ?? '') !== 'agent' || $missionId === '') {
            return ['detail' => null, 'repeated' => false];
        }
        $workspaceId = (string) $folder->getWorkspace()->getId();
        try {
            $mission = $this->store->get($missionId, $workspaceId);
        } catch (Throwable) {
            return ['detail' => null, 'repeated' => false];
        }
        $detail = trim((string) ($mission['payload']['failure_reason'] ?? ''));
        if ($detail === '') {
            $reported = MissionTools::reportedFailure($this->store->all('operation', $workspaceId, $missionId), $mission['payload']['attempt_id'] ?? null);
            $detail = trim((string) ($reported['reason'] ?? ''));
        }

        return [
            'detail' => $detail !== '' ? mb_substr($detail, 0, 500) : null,
            'repeated' => !empty($mission['payload']['stopped_on_repeated_error']),
        ];
    }

    /**
     * Notifies the step's responsible person(s) AND the process launcher directly in « My tasks »
     * when a step stops or an Agent hits a repeated error (08/12).
     *
     * @return list<string> created incident task ids
     */
    public function incidentTasks(
        array $run,
        array $node,
        array $step,
        string $reason,
        ?string $detail,
        WorkFolderEntity $folder,
        UserEntity $launcher,
        bool $blocked = true,
    ): array {
        $recipients = $this->incidentRecipients($run, $node, $step, $folder, $launcher);
        $processName = (string) ($run['payload']['name'] ?? '');
        $stepLabel = trim((string) ($node['label'] ?? '')) !== '' ? (string) $node['label'] : $processName;
        $taskIds = [];
        foreach ($recipients as $person) {
            $title = mb_substr($this->notices->within($person, static fn (): string => __(
                'Incident on “:step” (:process)',
                [':step' => $stepLabel, ':process' => $processName],
            )), 0, 255);
            $document = new DocumentEntity($folder->getWorkspace(), $launcher, new Model(null), new Title($title));
            $document->setContent(new Content(''));
            $document->setVisibility(Visibility::WORKSPACE);
            $document->setWorkFolder($folder);
            $task = new WorkFolderTaskEntity($folder, $title, $document, $launcher);
            $task->setPriority(WorkFolderTaskPriority::HIGH);
            if ($detail !== null && $detail !== '') {
                $task->setDescription($detail);
            }
            $task->setAssignee($person)->setMetadata([
                'process_run' => $run['id'],
                'process_node' => $node['id'],
                'process_kind' => 'incident',
                'process_name' => $processName,
                'process_incident' => [
                    'reason' => $reason,
                    'detail' => $detail ?? '',
                    'blocked' => $blocked,
                    'mission_id' => $step['mission_id'] ?? null,
                ] + array_filter(['stop' => $step['stop'] ?? null]),
            ] + FolderProgress::position($run, (string) $node['id']));
            $document->setExternalId(new ExternalId('work-folder-task:' . (string) $task->getId() . ':document'));
            $document->addMeta('work_folder_id', (string) $folder->getId())
                ->addMeta('work_folder_name', $folder->getName())
                ->addMeta('work_folder_task_id', (string) $task->getId());
            $this->documents->add($document);
            $this->tasks->add($task)->flush();
            if (!$blocked || !$person->getId()->equals($launcher->getId())) {
                $this->notices->fromProcess($task, $processName);
            }
            $taskIds[] = (string) $task->getId();
        }

        return $taskIds;
    }

    /**
     * Step owner(s) plus the process launcher, each once (08/12).
     *
     * @return list<UserEntity>
     */
    private function incidentRecipients(
        array $run,
        array $node,
        array $step,
        WorkFolderEntity $folder,
        UserEntity $launcher,
    ): array {
        $people = [(string) $launcher->getId() => $launcher];
        $roles = (array) ($run['payload']['roles'] ?? []);
        $whos = array_values(array_filter([
            $node['config']['who'] ?? null,
            ...((array) ($node['config']['others'] ?? [])),
        ], 'is_array'));
        if ($whos !== []) {
            foreach ($this->people($whos, $folder, $launcher, $roles) as $owner) {
                $people[(string) $owner->getId()] = $owner;
            }
        }
        $ids = array_values(array_unique(array_filter([
            ...((array) ($step['assignees'] ?? [])),
            $step['assignee'] ?? null,
            $step['owner_id'] ?? null,
        ], 'is_string')));
        $missionId = (string) ($step['mission_id'] ?? '');
        if ($missionId !== '') {
            try {
                $mission = $this->store->get($missionId, (string) $folder->getWorkspace()->getId());
                if (is_string($mission['owner_id'] ?? null) && $mission['owner_id'] !== '') {
                    $ids[] = $mission['owner_id'];
                }
            } catch (Throwable) {
            }
        }
        foreach (array_unique($ids) as $userId) {
            if (isset($people[$userId])) {
                continue;
            }
            try {
                $user = $this->entityManager->find(UserEntity::class, new Id($userId));
                if ($user instanceof UserEntity) {
                    $people[$userId] = $user;
                }
            } catch (Throwable) {
            }
        }

        return array_values($people);
    }

    /** Human-readable reason an Agent step failed or was blocked, if any. */
    public function failureDetail(array $node, array $step, WorkFolderEntity $folder): ?string
    {
        return $this->failureInfo($node, $step, $folder)['detail'];
    }

    /** The client's answer on a presentation of the folder, given after the step began. */
    /**
     * Whether the event a « Wait » block waits for came from the run's folders, or below them, since the step began.
     * Read from the events the routines hear (trou n°12).
     * ponytail: the workspace's 200 latest events each minute; a busier workspace needs a query by type.
     *
     * @param list<WorkFolderEntity> $folders
     */
    private function eventOutcome(string $type, array $folders, int $since): ?string
    {
        return $this->eventFound($type, $folders, $since) === null ? null : 'next';
    }

    /** Closes the task(s) created for a client or event wait step once its outcome is known. */
    private function finishWaitTask(array $step, ?string $port): ?string
    {
        if ($port === null) {
            return null;
        }
        $taskIds = array_values(array_filter((array) ($step['task_ids'] ?? [$step['task_id'] ?? null]), 'is_string'));
        if ($taskIds === []) {
            return $port;
        }
        $changed = false;
        foreach ($taskIds as $taskId) {
            try {
                $task = $this->tasks->ofId(new Id($taskId));
            } catch (Throwable) {
                continue;
            }
            if (!in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                $task->setStatus(WorkFolderTaskStatus::DONE);
                $changed = true;
            }
        }
        if ($changed) {
            $this->tasks->flush();
        }

        return $port;
    }

    /** A page still blank is no document yet (11/12): a file, or at least one letter or digit written. */
    public static function hasText(mixed $item): bool
    {
        return !$item instanceof DocumentEntity || $item->getAttachment() !== null
            || preg_match('/[\p{L}\p{N}]/u', strip_tags((string) $item->getContent()->value)) === 1;
    }

    /** The document of this id, or null. */
    private function document(string $id): ?AbstractLibraryItemEntity
    {
        try {
            return $this->documents->ofId(new Id($id));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The source of the event of this type come to the folder since then (a meeting, a document…).
     *
     * @param null|callable(string): bool $accept the sources that count, all of them when null
     */
    private function eventFound(string $type, array $folders, int $since, ?callable $accept = null): ?string
    {
        $ids = array_map(static fn (WorkFolderEntity $folder): string => (string) $folder->getId(), $folders);
        $workspace = (string) $folders[0]->getWorkspace()->getId();
        foreach ($this->store->list('trigger_event', $workspace, null, 200) as $event) {
            if ($event['created_at'] < $since) {
                return null;
            }
            $payload = $event['payload'];
            // The project a run makes for its tasks is no folder « created inside » for it (08/11).
            if (in_array((string) ($payload['source']['id'] ?? ''), $ids, true)) {
                continue;
            }
            $source = (string) ($payload['source']['id'] ?? '');
            if (
                ($payload['type'] ?? '') === $type && array_intersect($ids, $payload['folders'] ?? []) !== []
                && ($accept === null || $accept($source))
            ) {
                return $source;
            }
        }

        return null;
    }

    /**
     * « Meeting » or « Document » (08/11): over once the folder gets a meeting transcribed, or a document,
     * since the step began; its tasks then close as done. Tasks closed by hand: a meeting was held elsewhere
     * and the process goes on; a document never came and the process stops.
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    private function heldOutcome(string $type, array $step, array $folders): ?string
    {
        $taskIds = (array) ($step['task_ids'] ?? [$step['task_id'] ?? '']);
        // Made from a model (08/11): the document is there from the start; the task, done, ends the block.
        if (isset($step['document_id'])) {
            return $this->eachOutcome('task', $taskIds);
        }
        // « Client presentation » (08/11, 08/12): over once sent for review OR delivered live in a meeting.
        $found = $type === 'present'
            ? (isset($step['presented']) || $this->presentationSent($folders, (int) $step['started_at']) ? '' : null)
            : $this->eventFound(
                ProcessTemplates::HELD[$type],
                $folders,
                (int) $step['started_at'],
                // A page created in the Editor is blank at first (11/12): it counts once something is written.
                // ponytail: eventFound reads the workspace's 200 latest events; a page filled long after its
                // creation in a very busy workspace is missed. Then: a query by type and folder.
                $type === 'document' ? fn (string $id): bool => self::hasText($this->document($id)) : null,
            );
        if ($found !== null) {
            $page = $type === 'document' ? $this->document($found) : null;
            foreach ($taskIds as $taskId) {
                try {
                    $task = $this->tasks->ofId(new Id((string) $taskId));
                } catch (Throwable) {
                    continue;
                }
                // A page left without a name takes the step's (11/12), as its task has it.
                if ($page instanceof DocumentEntity && trim((string) $page->getTitle()->value) === '') {
                    $page->setTitle(new Title($task->getTitle()));
                    $this->entityManager->flush();
                }
                if (!in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
                    $task->setStatus(WorkFolderTaskStatus::DONE);
                }
            }
            $this->tasks->flush();

            // The meeting that came (08/11): kept, for the tasks decided in it.
            return $type === 'meeting' && $found !== '' ? self::HELD_PORT . $found : 'next';
        }
        $closed = $this->eachOutcome('task', $taskIds);
        if ($closed === 'next' && $type !== 'meeting') {
            return $type === 'document' ? '!no_document' : '!no_presentation';
        }

        return $closed;
    }

    /** No answer from the client by the due date (08/11): the way written for it, if any. */
    private static function silence(array $config, array $step, bool $working = false): ?string
    {
        $due = (int) ($config['due_days'] ?? 0);
        $silent = (string) ($config['silent'] ?? '');
        $falls = self::dueAt((int) $step['started_at'], $due, $working);

        return $due > 0 && $silent !== '' && ProcessClock::now() >= $falls ? self::SILENT . $silent : null;
    }

    /** Whether the run counts its deadlines in working days (11/11). */
    /** When the step next reminds the people it waits for (lot 4, 16/11), or null when it reminds no more. */
    public static function nextReminder(array $run, array $node, array $step): ?int
    {
        $config = (array) ($node['config'] ?? []);
        // A rhythm (11/11): one reminder after each of its delays, then no more; else every so many days.
        $plan = array_values(array_filter(array_map('intval', (array) ($config['remind_plan'] ?? []))));
        $sent = (int) ($step['reminders'] ?? 0);
        $days = $plan !== [] ? ($plan[$sent] ?? 0) : (int) ($config['remind_days'] ?? 0);
        if ($days <= 0 || !isset($step['started_at'])) {
            return null;
        }

        return self::dueAt((int) ($step['reminded_at'] ?? $step['started_at']), $days, self::countsWorkingDays($run));
    }

    public static function countsWorkingDays(array $run): bool
    {
        return ($run['payload']['working_days'] ?? false) === true;
    }

    /**
     * The moment a deadline falls (11/11): so many days after its start; in working days, Saturdays and
     * Sundays are skipped. Public holidays are not known: a deadline may fall on one.
     */
    public static function dueAt(int $from, int $days, bool $working = false): int
    {
        if (!$working) {
            return $from + 86400 * $days;
        }
        $date = (new DateTime())->setTimestamp($from);
        while ($days > 0) {
            $date->modify('+1 day');
            if ((int) $date->format('N') < 6) {
                --$days;
            }
        }

        return $date->getTimestamp();
    }

    /** A presentation of the folder sent for the client's review since then (08/11), whatever came of it. */
    private function presentationSent(array $folders, int $since): bool
    {
        $sent = [
            ClientPresentationEntity::REVIEW_REQUESTED, ClientPresentationEntity::REVIEW_APPROVED,
            ClientPresentationEntity::REVIEW_CHANGES_REQUESTED,
        ];
        foreach ($folders as $folder) {
            $found = $this->entityManager->getRepository(ClientPresentationEntity::class)
                ->findBy(['folder' => $folder, 'reviewStatus' => $sent], null, 50);
            foreach ($found as $presentation) {
                $changedAt = strtotime((string) ($presentation->getMetadata()['review']['changed_at'] ?? '')) ?: 0;
                if ($changedAt >= $since) {
                    return true;
                }
            }
        }

        return false;
    }

    private function clientOutcome(array $folders, int $since): ?string
    {
        $answered = [ClientPresentationEntity::REVIEW_APPROVED, ClientPresentationEntity::REVIEW_CHANGES_REQUESTED];
        // Folder by folder: a list of folders in one IN () never matched their binary ids (seen on the recette, 26/10).
        $presentations = [];
        foreach ($folders as $folder) {
            $found = $this->entityManager->getRepository(ClientPresentationEntity::class)
                ->findBy(['folder' => $folder, 'reviewStatus' => $answered], null, 50);
            array_push($presentations, ...$found);
        }
        foreach ($presentations as $presentation) {
            $changedAt = strtotime((string) ($presentation->getMetadata()['review']['changed_at'] ?? '')) ?: 0;
            if ($changedAt >= $since) {
                return $presentation->getReviewStatus() === ClientPresentationEntity::REVIEW_APPROVED ? 'yes' : 'no';
            }
        }

        return null;
    }
}
