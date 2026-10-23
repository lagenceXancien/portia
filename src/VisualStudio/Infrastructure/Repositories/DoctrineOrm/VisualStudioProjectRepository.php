<?php

declare(strict_types=1);

namespace VisualStudio\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Exceptions\VisualStudioProjectNotFoundException;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

class VisualStudioProjectRepository extends AbstractRepository implements VisualStudioProjectRepositoryInterface
{
    private const ENTITY_CLASS = VisualStudioProjectEntity::class;
    private const ALIAS = 'project';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(VisualStudioProjectEntity $project): static
    {
        $this->em->persist($project);
        return $this;
    }

    #[Override]
    public function remove(VisualStudioProjectEntity $project): static
    {
        $this->em->remove($project);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): VisualStudioProjectEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof VisualStudioProjectEntity) {
            return $object;
        }

        throw new VisualStudioProjectNotFoundException($id);
    }

    #[Override]
    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($workspace) {
            $qb->andWhere(self::ALIAS . '.workspace = :workspace')
                ->setParameter(':workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByWorkFolder(WorkFolderEntity $folder): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($folder) {
            $qb->andWhere(self::ALIAS . '.workFolder = :workFolder')
                ->setParameter(
                    ':workFolder',
                    $folder->getId()->getValue()->getBytes(),
                    Types::STRING,
                );
        });
    }

    #[Override]
    public function filterByUser(UserEntity $user): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($user) {
            $qb->andWhere(self::ALIAS . '.user = :user')
                ->setParameter(':user', $user->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterById(Id|array $ids): static
    {
        $ids = $ids instanceof Id ? [$ids] : $ids;
        return $this->filter(static function (QueryBuilder $qb) use ($ids) {
            if ($ids === []) {
                $qb->andWhere('1 = 0');
                return;
            }
            $qb->andWhere(self::ALIAS . '.id.value IN (:accessIds)')
                ->setParameter(
                    'accessIds',
                    array_map(static fn(Id $id): string => $id->getValue()->getBytes(), $ids),
                    \Doctrine\DBAL\ArrayParameterType::BINARY,
                );
        });
    }

    #[Override]
    public function filterByStatus(string $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status, Types::STRING);
        });
    }

    #[Override]
    public function sortByUpdated(SortDirection $dir): static
    {
        return $this->doSort($dir, 'updatedAt');
    }

    #[Override]
    public function sortByCreated(SortDirection $dir): static
    {
        return $this->doSort($dir, 'createdAt');
    }
}
