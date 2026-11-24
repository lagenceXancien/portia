<?php

declare(strict_types=1);

namespace WorkFolder\Infrastructure\Repositories\DoctrineOrm;

use DateTimeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderTaskNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkFolderTaskRepository extends AbstractRepository implements WorkFolderTaskRepositoryInterface
{
    private const ENTITY_CLASS = WorkFolderTaskEntity::class;
    private const ALIAS = 'task';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WorkFolderTaskEntity $task): static
    {
        $this->em->persist($task);
        return $this;
    }

    #[Override]
    public function remove(WorkFolderTaskEntity $task): static
    {
        $this->em->remove($task);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): WorkFolderTaskEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof WorkFolderTaskEntity) {
            return $object;
        }

        throw new WorkFolderTaskNotFoundException($id);
    }

    #[Override]
    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($folder) {
            $qb->andWhere(self::ALIAS . '.folder = :folder')
                ->setParameter(':folder', $folder->getId()->getValue()->getBytes(), Types::BINARY);
        });
    }

    #[Override]
    public function filterByFolders(array $folders): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($folders) {
            if ($folders === []) {
                $qb->andWhere('1 = 0');
                return;
            }

            $qb->andWhere(self::ALIAS . '.folder IN (:folders)')
                ->setParameter(
                    ':folders',
                    array_map(
                        static fn (WorkFolderEntity $folder): string => $folder->getId()->getValue()->getBytes(),
                        $folders,
                    ),
                    ArrayParameterType::BINARY,
                );
        });
    }

    #[Override]
    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($workspace) {
            $qb->join(self::ALIAS . '.folder', 'folder')
                ->andWhere('folder.workspace = :workspace')
                ->setParameter(':workspace', $workspace->getId()->getValue()->getBytes(), Types::BINARY);
        });
    }

    #[Override]
    public function filterByStatus(WorkFolderTaskStatus $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status->value, Types::STRING);
        });
    }

    #[Override]
    public function filterByAssignee(Id $userId): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($userId) {
            // The assignee, or one of the others who share the task (Yves 24/11).
            $qb->andWhere(
                '(' . self::ALIAS . '.assignee = :assignee OR ' . self::ALIAS . '.id.value IN ('
                . 'SELECT shared.id.value FROM ' . WorkFolderTaskEntity::class . ' shared '
                . 'JOIN shared.coAssignees co WHERE co.id.value = :assignee))'
            )
                ->setParameter(':assignee', $userId->getValue()->getBytes(), Types::BINARY);
        });
    }

    #[Override]
    public function filterByCreator(Id $userId): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($userId) {
            $qb->andWhere(self::ALIAS . '.user = :creator')
                ->setParameter(':creator', $userId->getValue()->getBytes(), Types::BINARY);
        });
    }

    /** ponytail: a scan within the workspace's tasks; an indexed column if they ever number in the tens of thousands. */
    #[Override]
    public function filterByMeeting(string $meetingId): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($meetingId) {
            $qb->andWhere(self::ALIAS . '.metadata LIKE :meeting')
                ->setParameter(':meeting', '%' . $meetingId . '%');
        });
    }

    #[Override]
    public function withOverviewRelations(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->innerJoin(self::ALIAS . '.folder', 'overviewFolder')->addSelect('overviewFolder')
                ->innerJoin(self::ALIAS . '.document', 'overviewDocument')->addSelect('overviewDocument')
                ->leftJoin(self::ALIAS . '.user', 'overviewUser')->addSelect('overviewUser');
        });
    }

    #[Override]
    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($start, $end) {
            if ($start) {
                $qb->andWhere(self::ALIAS . '.createdAt >= :createdStart')
                    ->setParameter(':createdStart', $start);
            }

            if ($end) {
                $qb->andWhere(self::ALIAS . '.createdAt <= :createdEnd')
                    ->setParameter(':createdEnd', $end);
            }
        });
    }

    #[Override]
    public function sortByCreated(SortDirection $dir): static
    {
        return $this->doSort($dir, 'createdAt');
    }

    #[Override]
    public function open(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->andWhere(self::ALIAS . '.status != :done')
                ->andWhere(self::ALIAS . '.status != :cancelled')
                ->setParameter(':done', WorkFolderTaskStatus::DONE->value, Types::STRING)
                ->setParameter(':cancelled', WorkFolderTaskStatus::CANCELLED->value, Types::STRING);
        });
    }

    #[Override]
    public function dueFirst(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->orderBy(self::ALIAS . '.dueAt', 'ASC')
                ->addOrderBy(self::ALIAS . '.sortOrder', 'ASC')
                ->addOrderBy(self::ALIAS . '.createdAt', 'DESC')
                ->addOrderBy(self::ALIAS . '.id.value', 'DESC');
        });
    }

    #[Override]
    public function manualOrder(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->orderBy(self::ALIAS . '.sortOrder', 'ASC')
                ->addOrderBy(self::ALIAS . '.createdAt', 'DESC')
                ->addOrderBy(self::ALIAS . '.id.value', 'DESC');
        });
    }
}
