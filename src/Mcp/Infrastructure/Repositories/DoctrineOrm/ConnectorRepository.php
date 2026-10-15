<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Repositories\DoctrineOrm;

use Category\Domain\Entities\CategoryEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\ValueObjects\ConnectorScope;
use Mcp\Domain\ValueObjects\Slug;
use Mcp\Domain\ValueObjects\Status;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Traversable;
use Workspace\Domain\Entities\WorkspaceEntity;

class ConnectorRepository extends AbstractRepository implements
    ConnectorRepositoryInterface
{
    private const ENTITY_CLASS = ConnectorEntity::class;
    private const ALIAS = 'connector';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ConnectorEntity $connector): static
    {
        $this->em->persist($connector);
        return $this;
    }

    #[Override]
    public function remove(ConnectorEntity $connector): static
    {
        $this->em->remove($connector);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): ConnectorEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof ConnectorEntity) {
            return $object;
        }

        throw new ConnectorNotFoundException($id);
    }

    #[Override]
    public function ofSlug(Slug $slug): ?ConnectorEntity
    {
        if ($slug->value === null) {
            return null;
        }

        $object = $this->em->getRepository(self::ENTITY_CLASS)
            ->findOneBy(['slug.value' => $slug->value]);

        return $object instanceof ConnectorEntity ? $object : null;
    }

    #[Override]
    public function filterByScope(ConnectorScope $scope): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($scope) {
            $qb->andWhere(self::ALIAS . '.scope = :scope')
                ->setParameter(':scope', $scope->value, Types::STRING);
        });
    }

    #[Override]
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        $id = $workspace instanceof WorkspaceEntity
            ? $workspace->getId()
            : $workspace;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.workspace = :workspace')
                ->setParameter(
                    ':workspace',
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function filterByCategory(Id|CategoryEntity $category): static
    {
        $id = $category instanceof CategoryEntity
            ? $category->getId()
            : $category;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.category = :category')
                ->setParameter(
                    ':category',
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function filterByStatus(Status $status): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter(':status', $status->value, Types::SMALLINT);
        });
    }

    #[Override]
    public function search(string $query): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($query) {
            $qb->andWhere(
                $qb->expr()->orX(
                    self::ALIAS . '.name.value LIKE :search',
                    self::ALIAS . '.slug.value LIKE :search',
                    self::ALIAS . '.serverUrl.value LIKE :search',
                )
            )->setParameter('search', '%' . $query . '%');
        });
    }

    #[Override]
    public function sort(SortDirection $dir): static
    {
        return $this->doSort($dir);
    }

    #[Override]
    public function startingAfter(ConnectorEntity $cursor): Traversable
    {
        return $this->doStartingAfter($cursor->getId());
    }

    #[Override]
    public function endingBefore(ConnectorEntity $cursor): Traversable
    {
        return $this->doEndingBefore($cursor->getId());
    }
}
