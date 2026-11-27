<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\LibraryItemFavoriteEntity;
use Ai\Domain\Repositories\LibraryItemFavoriteRepositoryInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;

class LibraryItemFavoriteRepository implements LibraryItemFavoriteRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    #[Override]
    public function add(LibraryItemFavoriteEntity $favorite): void
    {
        $this->em->persist($favorite);
    }

    #[Override]
    public function remove(LibraryItemFavoriteEntity $favorite): void
    {
        $this->em->remove($favorite);
    }

    #[Override]
    public function ofUserAndItem(UserEntity $user, AbstractLibraryItemEntity $item): ?LibraryItemFavoriteEntity
    {
        return $this->em->getRepository(LibraryItemFavoriteEntity::class)
            ->findOneBy(['user' => $user, 'libraryItem' => $item]);
    }

    #[Override]
    public function starredAmong(UserEntity $user, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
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
