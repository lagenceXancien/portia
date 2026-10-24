<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\AgentDefinitions;
use AgentWork\Application\MissionService;
use AgentWork\Domain\AuthorizationMode;
use AgentWork\Infrastructure\Persistence\MissionStore;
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
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

/**
 * What each block of a process does when its turn comes, and how its end is seen (trou n°13).
 * start() returns what the step keeps (its task, its mission, its time); outcome() reads it back:
 * null while it waits, the arrow to follow (next, yes, no), or « !reason » when the run must stop.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.StaticAccess)
 */
class ProcessSteps
{
    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $documents,
        private TaskAssignee $assignees,
        private TaskNotices $notices,
        private MissionStore $store,
        private EntityManagerInterface $entityManager,
        private ?MissionService $missions = null,
        private ?AgentDefinitions $agents = null,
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
        return match ($node['type']) {
            'task', 'approval' => $this->task($run, $node, $folder, $launcher),
            'agent' => ['mission_id' => $this->mission($run, $node, $folder, $launcher)],
            'notify' => $this->notify($node, $folder, $launcher),
            'wait' => ['until' => time() + 86400 * $node['config']['days'] + 3600 * $node['config']['hours']],
            default => [],
        };
    }

    /** $folders: the run's folder, then the one its tasks go in when they differ. */
    public function outcome(array $node, array $step, array $folders): ?string
    {
        $folder = $folders[0];
        return match ($node['type']) {
            'task', 'approval' => $this->taskOutcome($node['type'], (string) ($step['task_id'] ?? '')),
            'agent' => $this->missionOutcome($folder, (string) ($step['mission_id'] ?? '')),
            'client' => $this->clientOutcome($folders, (int) $step['started_at']),
            'wait' => time() >= (int) ($step['until'] ?? 0) ? 'next' : null,
            'end' => 'end',
            default => 'next',
        };
    }

    /** @param callable():string $line */
    public function tell(UserEntity $person, WorkFolderEntity $folder, callable $line): void
    {
        $this->notices->notice($person, $folder, 'process', $line);
    }

    /** The person behind « who »: the launcher, a named member, or whoever holds the position. */
    public function person(array $who, WorkFolderEntity $folder, UserEntity $launcher): UserEntity
    {
        if ($who['type'] === 'launcher') {
            return $launcher;
        }
        $members = $who['type'] === 'position'
            ? ($this->agents?->audience()->settings($folder->getWorkspace())['members'] ?? [])
            : [];
        foreach ($this->assignees->candidates($folder) as $candidate) {
            $candidateId = (string) $candidate->getId();
            $match = $who['type'] === 'user'
                ? $candidateId === $who['id']
                : ($members[$candidateId] ?? null) === $who['id'];
            if ($match) {
                return $candidate;
            }
        }
        throw new RuntimeException('no_one');
    }

    /** @return array{task_id: string, assignee: string, assignee_name: string} */
    private function task(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $assignee = $this->person($node['config']['who'], $folder, $launcher);
        $title = $node['label'] !== '' ? $node['label'] : $run['payload']['name'];
        $document = new DocumentEntity($folder->getWorkspace(), $launcher, new Model(null), new Title($title));
        $document->setContent(new Content(''));
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setWorkFolder($folder);
        $task = new WorkFolderTaskEntity($folder, $title, $document, $launcher);
        $task->setAssignee($assignee)->setMetadata([
            'process_run' => $run['id'], 'process_node' => $node['id'], 'process_kind' => $node['type'],
            'process_name' => $run['payload']['name'],
        ]);
        if ($node['config']['due_days'] > 0) {
            $task->setDueAt(new DateTime('+' . $node['config']['due_days'] . ' days'));
        }
        $document->setExternalId(new ExternalId('work-folder-task:' . (string) $task->getId() . ':document'));
        $document->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_name', $folder->getName())
            ->addMeta('work_folder_task_id', (string) $task->getId());
        $this->documents->add($document);
        $this->tasks->add($task)->flush();
        $this->notices->assigned($task, $launcher);
        $name = self::name($assignee);

        return [
            'task_id' => (string) $task->getId(), 'assignee' => (string) $assignee->getId(), 'assignee_name' => $name,
        ];
    }

    private function mission(array $run, array $node, WorkFolderEntity $folder, UserEntity $launcher): string
    {
        if ($this->missions === null) {
            throw new RuntimeException('agent_unavailable');
        }
        $config = $node['config'];
        $input = [
            'agent_id' => $config['agent_id'],
            // After the instruction: a run's title is its prompt's first line (essai du 24/10).
            'prompt' => $config['prompt'] . self::folderBrief($folder, $run['payload']['name']),
            'sources' => [['type' => 'work_folder', 'id' => $run['payload']['folder_id']]],
            'notify_email' => false,
            'authorization_mode' => AuthorizationMode::UNATTENDED_DEFAULT,
        ];
        // Without a cap the system sizes the budget, as for a request made in the chat.
        if ($config['credit_cap'] !== null) {
            $input += ['credit_cap' => $config['credit_cap'], 'accept_credit_cap' => true];
        }
        $count = (int) ($run['payload']['steps'][$node['id']]['count'] ?? 1);
        $key = 'process:' . $run['id'] . ':' . $node['id'] . ':' . $count;
        try {
            $mission = $this->missions->create($folder->getWorkspace(), $launcher, $input, $key, 'process');
        } catch (Throwable $error) {
            error_log('process agent: ' . $error->getMessage());
            throw new RuntimeException('agent_failed', 0, $error);
        }

        return (string) $mission['id'];
    }

    /**
     * What an Agent of a process knows of its folder before it starts: its sources are only
     * ids, so without these lines it could not even name the client (essai du 24/10).
     */
    private static function folderBrief(WorkFolderEntity $folder, string $process): string
    {
        $lines = ['This step belongs to the process « ' . $process . ' », launched on the folder « '
            . $folder->getName() . ' » (' . $folder->getType()->value . ').'];
        $facts = [
            'Summary' => $folder->getSummary(),
            'Industry' => $folder->getClientIndustry(),
            'Website' => $folder->getClientWebsite(),
            'Main need' => $folder->getClientPrimaryNeed(),
        ];
        foreach ($facts as $label => $value) {
            if (trim((string) $value) !== '') {
                $lines[] = $label . ': ' . mb_substr(trim((string) $value), 0, 2000);
            }
        }

        return "\n\n" . implode("\n", $lines);
    }

    private function notify(array $node, WorkFolderEntity $folder, UserEntity $launcher): array
    {
        $person = $this->person($node['config']['who'], $folder, $launcher);
        $message = $node['config']['message'] !== '' ? $node['config']['message'] : $node['label'];
        $this->tell($person, $folder, static fn (): string => $message);

        return ['assignee_name' => self::name($person)];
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
        if ($type === 'task') {
            return 'next';
        }

        return $status === WorkFolderTaskStatus::DONE ? 'yes' : 'no';
    }

    private function missionOutcome(WorkFolderEntity $folder, string $missionId): ?string
    {
        try {
            $mission = $this->store->get($missionId, (string) $folder->getWorkspace()->getId());
        } catch (Throwable) {
            return '!agent_failed';
        }

        return match ($mission['status']) {
            'succeeded' => 'next',
            'failed', 'cancelled' => '!agent_failed',
            default => null,
        };
    }

    /** The client's answer on a presentation of the folder, given after the step began. */
    private function clientOutcome(array $folders, int $since): ?string
    {
        $answered = [ClientPresentationEntity::REVIEW_APPROVED, ClientPresentationEntity::REVIEW_CHANGES_REQUESTED];
        $presentations = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(ClientPresentationEntity::class, 'p')
            ->where('p.folder IN (:folders)')
            ->andWhere('p.reviewStatus IN (:answered)')
            ->setParameter('folders', $folders)
            ->setParameter('answered', $answered)
            ->setMaxResults(50)
            ->getQuery()
            ->getResult();
        foreach ($presentations as $presentation) {
            $changedAt = strtotime((string) ($presentation->getMetadata()['review']['changed_at'] ?? '')) ?: 0;
            if ($changedAt >= $since) {
                return $presentation->getReviewStatus() === ClientPresentationEntity::REVIEW_APPROVED ? 'yes' : 'no';
            }
        }

        return null;
    }
}
