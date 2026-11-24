<?php

declare(strict_types=1);

namespace Dataset\Infrastructure\Repositories\DoctrineOrm;

use Ai\Domain\ValueObjects\Visibility;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Dataset\Domain\ValueObjects\Scope;
use Dataset\Domain\ValueObjects\SortParameter;
use Dataset\Domain\ValueObjects\Type;
use DateTimeInterface;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use Iterator;
use Override;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class DataUnitRepository extends AbstractRepository implements
    DataUnitRepositoryInterface
{
    private const ENTITY_CLASS = AbstractDataUnitEntity::class;
    private const ALIAS = 'data_unit';
    private ?SortParameter $sortParameter = null;

    /**
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(AbstractDataUnitEntity $unit): static
    {
        $this->em->persist($unit);
        return $this;
    }

    #[Override]
    public function remove(AbstractDataUnitEntity $unit): static
    {
        $this->em->remove($unit);
        return $this;
    }

    #[Override]
    public function isInUse(Id|AbstractDataUnitEntity $unit): bool
    {
        $id = $unit instanceof AbstractDataUnitEntity
            ? $unit->getId()
            : $unit;

        $sql = <<<'SQL'
            SELECT CASE WHEN
                EXISTS (
                    SELECT 1 FROM assistant_data_unit
                    WHERE data_unit_id = :assistant_unit
                )
                OR EXISTS (
                    SELECT 1 FROM preset_data_unit
                    WHERE data_unit_id = :preset_unit
                )
            THEN 1 ELSE 0 END
            SQL;

        return (bool) $this->em->getConnection()->fetchOne(
            $sql,
            [
                'assistant_unit' => $id->getValue()->getBytes(),
                'preset_unit' => $id->getValue()->getBytes(),
            ],
            [
                'assistant_unit' => ParameterType::BINARY,
                'preset_unit' => ParameterType::BINARY,
            ]
        );
    }

    #[Override]
    public function ofId(Id $id): AbstractDataUnitEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);

        if ($object instanceof AbstractDataUnitEntity) {
            return $object;
        }

        throw new DataUnitNotFoundException($id);
    }

    #[Override]
    public function filterByUser(Id|UserEntity $user): static
    {
        $id = $user instanceof UserEntity
            ? $user->getId()
            : $user;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.user = :user')
                ->setParameter(
                    ':user',
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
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
    public function filterById(Id|array $ids): static
    {
        $ids = $ids instanceof Id ? [$ids] : $ids;
        return $this->filter(static function (QueryBuilder $qb) use ($ids): void {
            if ($ids === []) {
                $qb->andWhere('1 = 0');
                return;
            }
            $qb->andWhere(self::ALIAS . '.id.value IN (:accessIds)')
                ->setParameter(
                    'accessIds',
                    array_map(static fn (Id $id): string => $id->getValue()->getBytes(), $ids),
                    \Doctrine\DBAL\ArrayParameterType::BINARY,
                );
        });
    }

    #[Override]
    public function excludeOwnedBy(Id|UserEntity $user): static
    {
        $id = $user instanceof UserEntity ? $user->getId() : $user;
        return $this->filter(static function (QueryBuilder $qb) use ($id): void {
            $qb->andWhere(self::ALIAS . '.user IS NULL OR ' . self::ALIAS . '.user != :excludedUser')
                ->setParameter('excludedUser', $id->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByAccessScope(
        Scope $scope,
        null|Id|UserEntity $user = null,
        null|Id|WorkspaceEntity $workspace = null
    ): static {
        $uid = null;
        $wid = null;

        if ($user) {
            $uid = $user instanceof UserEntity
                ? $user->getId()
                : $user;
        }

        if ($workspace) {
            $wid = $workspace instanceof WorkspaceEntity
                ? $workspace->getId()
                : $workspace;
        }

        if ($scope === Scope::PRIVATE) {
            if (!$user || !$workspace) {
                return $this->filter(static function (QueryBuilder $qb): void {
                    $qb->andWhere('1 = 0');
                });
            }

            return $this->filterByUser($user)->filterByWorkspace($workspace);
        }

        if ($scope === Scope::TEAM && $uid && $wid) {
            return $this->filter(static function (QueryBuilder $qb) use ($uid) {
                $qb->andWhere(self::ALIAS . '.user != :user')
                    ->andWhere(
                        self::ALIAS
                            . '.visibility IN (:public_workspace_visibility)'
                    )
                    ->setParameter(
                        ':user',
                        $uid->getValue()->getBytes(),
                        Types::STRING
                    )
                    ->setParameter(':public_workspace_visibility', [
                        Visibility::WORKSPACE->value,
                        Visibility::PUBLIC->value,
                    ]);
            })->filterByWorkspace($workspace);
        }

        if ($scope === Scope::ACCESSIBLE && $uid && $wid) {
            return $this->filter(function (QueryBuilder $qb) use ($uid, $wid) {
                $conditions = $qb->expr()->orX();

                // User owned
                $conditions->add($qb->expr()->andX(
                    self::ALIAS . '.user = :user',
                    self::ALIAS . '.workspace = :workspace',
                    self::ALIAS . '.visibility = :private_visibility'
                ));
                $qb->setParameter(
                    ':private_visibility',
                    Visibility::PRIVATE->value,
                    Types::STRING
                );

                // Workspace shared access
                $conditions->add($qb->expr()->andX(
                    self::ALIAS . '.workspace = :workspace',
                    self::ALIAS . '.visibility = :workspace_visibility'
                ));
                $qb->setParameter(
                    ':workspace_visibility',
                    Visibility::WORKSPACE->value,
                    Types::STRING
                );

                // Public units still belong to a workspace. Do not leak them
                // into another tenant's source browser.
                $conditions->add($qb->expr()->andX(
                    self::ALIAS . '.workspace = :workspace',
                    self::ALIAS . '.visibility = :public_visibility'
                ));
                $qb->setParameter(
                    ':public_visibility',
                    Visibility::PUBLIC->value,
                    Types::STRING
                );

                $qb
                    ->setParameter(
                        ':user',
                        $uid->getValue()->getBytes(),
                        Types::STRING
                    )
                    ->setParameter(
                        ':workspace',
                        $wid->getValue()->getBytes(),
                        Types::STRING
                    );

                $qb->andWhere($conditions);
            });
        }

        return $this;
    }

    #[Override]
    public function filterByType(Type $type): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($type) {
            match ($type) {
                Type::FILE => $qb->resetDQLPart('from')
                    ->from(FileUnitEntity::class, self::ALIAS),

                Type::LINK => $qb->resetDQLPart('from')
                    ->from(LinkUnitEntity::class, self::ALIAS),
            };

            $qb->andWhere(self::ALIAS . ' INSTANCE OF :type')
                ->setParameter(':type', $type->value, Types::STRING);
        });
    }

    #[Override]
    public function search(string $terms): static
    {
        return $this->filter(
            static function (QueryBuilder $qb) use ($terms) {
                $qb->andWhere(
                    $qb->expr()->orX(
                        self::ALIAS . '.title.value LIKE :search',
                    )
                )->setParameter('search', '%' . $terms . '%');
            }
        );
    }

    #[Override]
    public function sort(
        SortDirection $dir,
        ?SortParameter $param = null
    ): static {
        $cloned = $this->doSort($dir, $this->getSortKey($param));
        $cloned->sortParameter = $param;

        return $cloned;
    }

    #[Override]
    public function startingAfter(AbstractDataUnitEntity $cursor): Iterator
    {
        return $this->doStartingAfter(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    #[Override]
    public function endingBefore(AbstractDataUnitEntity $cursor): Iterator
    {
        return $this->doEndingBefore(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    /**
     * Returns the sort key based on the given SortParameter.
     *
     * @param SortParameter $param The sort parameter.
     * @return null|string The sort key or null if the sort parameter is not
     * recognized.
     */
    private function getSortKey(
        ?SortParameter $param
    ): ?string {
        return match ($param) {
            SortParameter::ID => 'id.value',
            SortParameter::CREATED_AT => 'createdAt',
            SortParameter::UPDATED_AT => 'updatedAt',
            SortParameter::TITLE => 'title.value',
            default => null
        };
    }

    /**
     * Returns the compare value based on the current sort parameter
     * and the given AbstractDataUnitEntity.
     *
     * @param AbstractDataUnitEntity $cursor The data unit entity to compare.
     * @return null|string|DateTimeInterface The compare value or null if the
     * sort parameter is not recognized.
     */
    private function getCompareValue(
        AbstractDataUnitEntity $cursor
    ): null|string|DateTimeInterface {
        return match ($this->sortParameter) {
            SortParameter::ID => $cursor->getId()->getValue()->getBytes(),
            SortParameter::CREATED_AT => $cursor->getCreatedAt(),
            SortParameter::UPDATED_AT => $cursor->getUpdatedAt(),
            SortParameter::TITLE => $cursor->getTitle()->value,
            default => null
        };
    }
}
