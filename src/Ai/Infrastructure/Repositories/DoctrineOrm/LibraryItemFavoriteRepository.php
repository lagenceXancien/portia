<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\LibraryItemFavoriteEntity;
use Ai\Domain\Repositories\LibraryItemFavoriteRepositoryInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;

class LibraryItemFavoriteRepository implements LibraryItemFavoriteRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[Override]
    public function add(LibraryItemFavoriteEntity $favorite): bool
    {
        // Two requests can both find no star and both add one. Left to the flush, the second would
        // break the unique index there, close the entity manager and answer 500. Written here, it is
        // caught: the star exists, which is all that was asked.
        $connection = $this->entityManager->getConnection();
        try {
            $connection->insert('library_item_favorite', [
                'id' => $favorite->getId()->getValue()->getBytes(),
                'user_id' => $favorite->getUser()->getId()->getValue()->getBytes(),
                'library_item_id' => $favorite->getLibraryItem()->getId()->getValue()->getBytes(),
                'workspace_id' => $favorite->getWorkspace()->getId()->getValue()->getBytes(),
                'created_at' => $favorite->getCreatedAt()->format(
                    $connection->getDatabasePlatform()->getDateTimeFormatString()
                ),
            ], [
                'id' => ParameterType::BINARY,
                'user_id' => ParameterType::BINARY,
                'library_item_id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    #[Override]
    public function remove(LibraryItemFavoriteEntity $favorite): void
    {
        $this->entityManager->remove($favorite);
    }

    #[Override]
    public function ofUserAndItem(UserEntity $user, AbstractLibraryItemEntity $item): ?LibraryItemFavoriteEntity
    {
        return $this->entityManager->getRepository(LibraryItemFavoriteEntity::class)
            ->findOneBy(['user' => $user, 'libraryItem' => $item]);
    }

    #[Override]
    public function starredAmong(UserEntity $user, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(favorite.libraryItem) AS item')
            ->from(LibraryItemFavoriteEntity::class, 'favorite')
            ->where('favorite.user = :user')
            ->andWhere('IDENTITY(favorite.libraryItem) IN (:items)')
            ->setParameter('user', $user->getId()->getValue()->getBytes(), Types::BINARY)
            ->setParameter(
                'items',
                array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), $itemIds),
                ArrayParameterType::BINARY,
            )
            ->getQuery()
            ->getScalarResult();

        return array_map(
            static fn(array $row): string => Uuid::fromBytes((string) $row['item'])->toString(),
            $rows,
        );
    }
}
