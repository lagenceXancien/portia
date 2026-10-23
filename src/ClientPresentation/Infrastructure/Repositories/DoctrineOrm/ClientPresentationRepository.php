<?php

declare(strict_types=1);

namespace ClientPresentation\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ClientPresentationRepository extends AbstractRepository implements ClientPresentationRepositoryInterface
{
    private const ENTITY_CLASS = ClientPresentationEntity::class;
    private const ALIAS = 'presentation';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ClientPresentationEntity $presentation): static
    {
        $this->em->persist($presentation);
        return $this;
    }

    #[Override]
    public function remove(ClientPresentationEntity $presentation): static
    {
        $this->em->remove($presentation);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): ClientPresentationEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);
        if ($object instanceof ClientPresentationEntity) {
            return $object;
        }

        throw new ClientPresentationNotFoundException($id);
    }

    #[Override]
    public function ofPublicToken(string $token): ClientPresentationEntity
    {
        $object = $this->em->getRepository(self::ENTITY_CLASS)->findOneBy(['publicToken' => $token]);
        if ($object instanceof ClientPresentationEntity) {
            return $object;
        }

        throw new ClientPresentationNotFoundException($token);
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
    public function filterByUser(UserEntity $user): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($user) {
            $qb->andWhere(self::ALIAS . '.user = :user')
                ->setParameter(':user', $user->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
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
