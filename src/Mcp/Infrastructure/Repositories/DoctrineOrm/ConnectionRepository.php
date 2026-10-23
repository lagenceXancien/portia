<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTime;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\ValueObjects\ConnectionState;
use Mcp\Domain\ValueObjects\Status;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ConnectionRepository extends AbstractRepository implements
    ConnectionRepositoryInterface
{
    private const ENTITY_CLASS = ConnectionEntity::class;
    private const ALIAS = 'connection';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ConnectionEntity $connection): static
    {
        $this->em->persist($connection);
        return $this;
    }

    #[Override]
    public function remove(ConnectionEntity $connection): static
    {
        $this->em->remove($connection);
        return $this;
    }

    #[Override]
    public function reload(ConnectionEntity $connection): void
    {
        $this->em->refresh($connection);
    }

    #[Override]
    public function ofId(Id $id): ConnectionEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof ConnectionEntity) {
            return $object;
        }

        throw new ConnectionNotFoundException($id);
    }

    #[Override]
    public function ofUser(
        ConnectorEntity $connector,
        WorkspaceEntity $workspace,
        UserEntity $user
    ): ?ConnectionEntity {
        $object = $this->query()
            ->andWhere(self::ALIAS . '.connector = :connector')
            ->andWhere(self::ALIAS . '.workspace = :workspace')
            ->andWhere(self::ALIAS . '.user = :user')
            ->setParameter(':connector', $connector->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter(':workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter(':user', $user->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $object instanceof ConnectionEntity ? $object : null;
    }

    #[Override]
    public function filterByConnector(Id|ConnectorEntity $connector): static
    {
        return $this->filterByRelation(
            'connector',
            $connector instanceof ConnectorEntity ? $connector->getId() : $connector
        );
    }

    #[Override]
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        return $this->filterByRelation(
            'workspace',
            $workspace instanceof WorkspaceEntity ? $workspace->getId() : $workspace
        );
    }

    #[Override]
    public function filterByUser(Id|UserEntity $user): static
    {
        return $this->filterByRelation(
            'user',
            $user instanceof UserEntity ? $user->getId() : $user
        );
    }

    #[Override]
    public function filterByState(ConnectionState $state): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($state) {
            $qb->andWhere(self::ALIAS . '.state = :state')
                ->setParameter(':state', $state->value, Types::STRING);
        });
    }

    #[Override]
    public function filterByRefreshDue(): static
    {
        return $this->filter(static function (QueryBuilder $qb) {
            $qb->innerJoin(self::ALIAS . '.connector', 'due_connector')
                ->andWhere(self::ALIAS . '.state = :due_state')
                ->andWhere(self::ALIAS . '.status = :due_status')
                ->andWhere('due_connector.status = :due_status')
                ->andWhere($qb->expr()->orX(
                    self::ALIAS . '.toolsRefreshAt IS NULL',
                    self::ALIAS . '.toolsRefreshAt <= :due_now'
                ))
                ->setParameter(':due_state', ConnectionState::READY->value, Types::STRING)
                ->setParameter(':due_status', Status::ACTIVE->value, Types::SMALLINT)
                ->setParameter(':due_now', new DateTime(), Types::DATETIME_MUTABLE)
                // Never refreshed sorts first in MySQL's ascending order.
                ->orderBy(self::ALIAS . '.toolsRefreshAt', 'ASC');
        });
    }

    private function filterByRelation(string $field, Id $id): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($field, $id) {
            $qb->andWhere(self::ALIAS . ".{$field} = :{$field}")
                ->setParameter(
                    ":{$field}",
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function sort(SortDirection $dir): static
    {
        return $this->doSort($dir);
    }

    #[Override]
    public function startingAfter(ConnectionEntity $cursor): Traversable
    {
        return $this->doStartingAfter($cursor->getId());
    }

    #[Override]
    public function endingBefore(ConnectionEntity $cursor): Traversable
    {
        return $this->doEndingBefore($cursor->getId());
    }
}
