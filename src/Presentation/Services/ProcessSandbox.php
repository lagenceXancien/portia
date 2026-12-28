<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\AgentDefinitions;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityRepository;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Shared\Domain\ValueObjects\Id;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Infrastructure\Repositories\DoctrineOrm\UserRepository;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Exceptions\WorkFolderTaskNotFoundException;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderRepository;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderTaskRepository;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The process engine on a copy that touches nothing (lot D1, 28/12): the ProcessRuns of a real run, with records, a
 * folder, tasks and documents that live in memory for one case of a trial.
 *
 * Its repositories are the real ones without their connection: what a trial needs is written here, and anything else
 * the engine would come to ask fails, rather than reaching the real data. Nobody is told, no application is called
 * (only the description of its actions is read), no Agent works.
 */
final class ProcessSandbox
{
    public readonly ProcessRuns $runs;
    public readonly ProcessTrialSteps $steps;
    public readonly MissionStore $store;
    public readonly WorkFolderEntity $folder;
    public readonly WorkFolderTaskRepository $tasks;
    /** @var array<string,UserEntity> */
    public readonly array $people;
    private LibraryItemRepositoryInterface $documents;
    private ProcessTemplates $templates;
    private Connection $records;

    public function __construct(
        private WorkspaceEntity $workspace,
        private UserEntity $launcher,
        ProcessTrialCase $case,
        AgentDefinitions $agents,
        ProcessActions $actions,
        DocumentTemplates $models,
    ) {
        $this->records = self::memory();
        $this->store = new MissionStore($this->records);
        $this->templates = new ProcessTemplates($this->store);
        $this->people = self::everyone($workspace, $launcher);
        // Never saved: no entity the application keeps knows it.
        $this->folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, __('Trial project'), $launcher);
        $folders = self::folders($this->folder);
        $users = self::users($this->people);
        $this->tasks = self::tasks();
        $this->documents = self::documents();
        $steps = new ProcessTrialSteps(
            $this->tasks,
            $this->documents,
            self::assignees($users),
            self::notices(),
            $this->store,
            self::entities($this->people),
            null,
            $agents,
            self::folderWork($folders),
            $models,
            $actions,
        );
        $steps->case = $case;
        $steps->records = $this->store;
        $this->steps = $steps;
        $this->runs = new ProcessRuns(
            $this->store,
            $this->templates,
            $steps,
            $folders,
            self::folderService(),
            $users,
            $this->tasks,
        );
    }

    /**
     * Published and launched as a real one, in memory.
     *
     * @param array<string,mixed> $process
     * @param array<string,string> $answers
     * @return array<string,mixed> the run
     */
    public function launch(array $process, array $answers): array
    {
        // Who may launch it, and what starts after it, are not part of what it does.
        $alone = array_diff_key($process, ['id' => 1, 'launched_by' => 1, 'then' => 1]);
        $published = $this->templates->save(
            (string) $this->workspace->getId(),
            (string) $this->launcher->getId(),
            $alone,
        );

        return $this->runs->launch((string) $published['id'], $this->folder, $this->launcher, answers: $answers);
    }

    /** @return array<string,mixed> the run as it stands */
    public function run(string $runId): array
    {
        return $this->store->get($runId);
    }

    /** What a block waits for comes to the project: a document, an answer, a meeting. */
    public function event(array $run, string $type): void
    {
        $source = (string) new Id();
        if ($type === ProcessTemplates::HELD['document']) {
            $document = new DocumentEntity(
                $this->workspace,
                $this->launcher,
                new Model(null),
                new Title(__('Trial document')),
            );
            $document->setContent(new Content(__('Trial document')));
            $this->documents->add($document);
            $source = (string) $document->getId();
        }
        $event = $this->store->create('trigger_event', (string) $this->workspace->getId(), '', 'trial:' . $source, [
            'type' => $type, 'source' => ['id' => $source], 'folders' => [(string) $run['payload']['folder_id']],
        ]);
        // The store writes the real time; the engine compares it with the time of the trial.
        $this->records->update('agent_work_record', ['created_at' => ProcessClock::now()], ['id' => $event['id']]);
    }

    private static function memory(): Connection
    {
        $records = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($records->getDatabasePlatform()) as $sql) {
            $records->executeStatement($sql);
        }

        return $records;
    }

    /** @return array<string,UserEntity> */
    private static function everyone(WorkspaceEntity $workspace, UserEntity $launcher): array
    {
        $people = [];
        foreach ([$launcher, $workspace->getOwner(), ...$workspace->getUsers()] as $person) {
            $people[(string) $person->getId()] = $person;
        }

        return $people;
    }

    private static function tasks(): WorkFolderTaskRepository
    {
        return new class extends WorkFolderTaskRepository {
            /** @var array<string,WorkFolderTaskEntity> */
            private array $kept = [];

            public function __construct()
            {
            }

            public function add(WorkFolderTaskEntity $task): static
            {
                $this->kept[(string) $task->getId()] = $task;

                return $this;
            }

            public function ofId(Id $id): WorkFolderTaskEntity
            {
                return $this->kept[(string) $id] ?? throw new WorkFolderTaskNotFoundException($id);
            }

            public function flush(): void
            {
            }
        };
    }

    private static function documents(): LibraryItemRepository
    {
        return new class extends LibraryItemRepository {
            /** @var array<string,AbstractLibraryItemEntity> */
            private array $kept = [];

            public function __construct()
            {
            }

            public function add(AbstractLibraryItemEntity $item): LibraryItemRepositoryInterface
            {
                $this->kept[(string) $item->getId()] = $item;

                return $this;
            }

            public function ofId(Id $id): AbstractLibraryItemEntity
            {
                return $this->kept[(string) $id] ?? throw new RuntimeException('trial_document_unknown');
            }

            public function flush(): void
            {
            }
        };
    }

    private static function folders(WorkFolderEntity $folder): WorkFolderRepository
    {
        return new class ($folder) extends WorkFolderRepository {
            /** @var array<string,WorkFolderEntity> */
            private array $kept = [];

            public function __construct(WorkFolderEntity $folder)
            {
                $this->add($folder);
            }

            public function add(WorkFolderEntity $folder): static
            {
                $this->kept[(string) $folder->getId()] = $folder;

                return $this;
            }

            public function ofId(Id $id): WorkFolderEntity
            {
                return $this->kept[(string) $id] ?? throw new WorkFolderNotFoundException($id);
            }
        };
    }

    /** @param array<string,UserEntity> $people */
    private static function users(array $people): UserRepository
    {
        return new class ($people) extends UserRepository {
            /** @param array<string,UserEntity> $people */
            public function __construct(private array $people)
            {
            }

            public function ofId(Id $id): UserEntity
            {
                return $this->people[(string) $id] ?? throw new UserNotFoundException($id);
            }
        };
    }

    /** Everyone in the workspace sees the trial's project: who sees the real one is checked when it is launched. */
    private static function assignees(UserRepository $users): TaskAssignee
    {
        return new class ($users) extends TaskAssignee {
            public function canBeAssigned(UserEntity $user, WorkFolderEntity $folder): bool
            {
                $workspace = $folder->getWorkspace();

                return $workspace->hasUser($user) || $workspace->getOwner()->getId()->equals($user->getId());
            }
        };
    }

    private static function notices(): TaskNotices
    {
        return new class extends TaskNotices {
            public function __construct()
            {
            }

            public function assigned(WorkFolderTaskEntity $task, UserEntity $giver, ?array $people = null): void
            {
            }

            public function fromProcess(WorkFolderTaskEntity $task, string $process): void
            {
            }

            /** Read by whoever makes the trial, in their language already. */
            public function within(UserEntity $person, callable $line): string
            {
                return (string) $line();
            }

            public function notice(
                UserEntity $person,
                WorkFolderEntity $folder,
                string $kind,
                callable $line,
                ?string $due = null,
            ): void {
            }
        };
    }

    /** @param array<string,UserEntity> $people */
    private static function entities(array $people): EntityManagerDecorator
    {
        return new class ($people) extends EntityManagerDecorator {
            /** @param array<string,UserEntity> $people */
            public function __construct(private array $people)
            {
            }

            public function find(
                string $className,
                mixed $id,
                LockMode|int|null $lockMode = null,
                int|null $lockVersion = null,
            ): ?object {
                return $className === UserEntity::class ? $this->people[(string) $id] ?? null : null;
            }

            /** Only the presentations sent to a client are asked for: there are none in a trial. */
            public function getRepository(string $className): EntityRepository
            {
                return new class extends EntityRepository {
                    public function __construct()
                    {
                    }

                    public function findBy(
                        array $criteria,
                        ?array $orderBy = null,
                        ?int $limit = null,
                        ?int $offset = null,
                    ): array {
                        return [];
                    }
                };
            }

            public function flush(): void
            {
            }
        };
    }

    private static function folderWork(WorkFolderRepository $folders): ProcessFolders
    {
        return new class ($folders) extends ProcessFolders {
            public function __construct(private WorkFolderRepository $kept)
            {
            }

            public function apply(array $config, WorkFolderEntity $folder, UserEntity $launcher): array
            {
                $name = trim((string) ($config['name'] ?? ''));
                $done = ['made' => array_map('strval', array_values((array) ($config['subfolders'] ?? [])))];
                if ($name !== '' && !str_contains($name, '{')) {
                    $opened = new WorkFolderEntity($folder->getWorkspace(), WorkFolderType::PROJECT, $name, $launcher);
                    $this->kept->add($opened);
                    $done += ['folder_id' => (string) $opened->getId(), 'folder_name' => $opened->getName()];
                }

                return $done + (empty($config['team']) ? [] : ['team' => (string) $config['team']]);
            }
        };
    }

    private static function folderService(): WorkFolderService
    {
        return new class extends WorkFolderService {
            public function __construct()
            {
            }
        };
    }
}
