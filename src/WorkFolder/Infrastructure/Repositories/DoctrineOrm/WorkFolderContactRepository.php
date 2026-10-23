<?php

declare(strict_types=1);

namespace WorkFolder\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Iterator;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Exceptions\WorkFolderContactNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;

class WorkFolderContactRepository extends AbstractRepository implements WorkFolderContactRepositoryInterface
{
    private const ENTITY_CLASS = WorkFolderContactEntity::class;
    private const ALIAS = 'contact';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WorkFolderContactEntity $contact): static
    {
        $this->em->persist($contact);
        return $this;
    }

    #[Override]
    public function remove(WorkFolderContactEntity $contact): static
    {
        $this->em->remove($contact);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): WorkFolderContactEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof WorkFolderContactEntity) {
            return $object;
        }

        throw new WorkFolderContactNotFoundException($id);
    }

    #[Override]
    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($folder) {
            $qb->andWhere(self::ALIAS . '.folder = :folder')
                ->setParameter(':folder', $folder->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function sortByCreated(SortDirection $dir): static
    {
        return $this->doSort($dir, 'createdAt');
    }

    #[Override]
    public function recentFirst(): Iterator
    {
        yield from $this->sortByCreated(SortDirection::DESC);
    }
}
