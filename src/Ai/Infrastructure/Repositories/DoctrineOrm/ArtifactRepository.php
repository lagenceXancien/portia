<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Exceptions\ArtifactNotFoundException;
use Ai\Domain\Repositories\ArtifactRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Override;

class ArtifactRepository implements ArtifactRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $em
    ) {}

    #[Override]
    public function add(ArtifactEntity $artifact): ArtifactRepositoryInterface
    {
        $this->em->persist($artifact);
        return $this;
    }

    #[Override]
    public function remove(ArtifactEntity $artifact): ArtifactRepositoryInterface
    {
        $this->em->remove($artifact);
        return $this;
    }

    #[Override]
    public function ofIdentifier(
        ConversationEntity $conversation,
        string $identifier
    ): ArtifactEntity {
        $artifact = $this->find($conversation, $identifier);

        if (!$artifact) {
            throw new ArtifactNotFoundException($identifier);
        }

        return $artifact;
    }

    #[Override]
    public function hasIdentifier(
        ConversationEntity $conversation,
        string $identifier
    ): bool {
        return $this->find($conversation, $identifier) !== null;
    }

    private function find(
        ConversationEntity $conversation,
        string $identifier
    ): ?ArtifactEntity {
        // Ids are embedded UUID value objects stored as binary, so the
        // relation is matched on the raw bytes the way LibraryItemRepository
        // does — passing the entity itself does not convert cleanly.
        $qb = $this->em->createQueryBuilder()
            ->select('a')
            ->from(ArtifactEntity::class, 'a')
            ->where('a.conversation = :conversation')
            ->andWhere('a.identifier = :identifier')
            ->setParameter(
                'conversation',
                $conversation->getId()->getValue()->getBytes(),
                Types::STRING
            )
            ->setParameter('identifier', $identifier)
            ->setMaxResults(1);

        try {
            /** @var ArtifactEntity */
            return $qb->getQuery()->getSingleResult();
        } catch (NoResultException | NonUniqueResultException) {
            return null;
        }
    }
}
