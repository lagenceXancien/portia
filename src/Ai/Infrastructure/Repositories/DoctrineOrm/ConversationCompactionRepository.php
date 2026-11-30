<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Ai\Application\Services\Context\CompactionSnapshot;
use Ai\Domain\Entities\ConversationCompactionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Repositories\ConversationCompactionRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Override;

final class ConversationCompactionRepository implements ConversationCompactionRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    #[Override]
    public function add(ConversationCompactionEntity $compaction): self
    {
        $this->em->persist($compaction);

        return $this;
    }

    #[Override]
    public function findByConversation(ConversationEntity $conversation): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('c')
            ->from(ConversationCompactionEntity::class, 'c')
            ->where('c.conversation = :conversation')
            ->setParameter(
                'conversation',
                $conversation->getId()->getValue()->getBytes(),
                Types::BINARY,
            )
            ->orderBy('c.createdAt', 'ASC');

        /** @var list<ConversationCompactionEntity> $rows */
        $rows = $qb->getQuery()->getResult();

        return $rows;
    }

    #[Override]
    public function forConversation(ConversationEntity $conversation): array
    {
        $snapshots = [];
        foreach ($this->findByConversation($conversation) as $entity) {
            $snapshot = $entity->toSnapshot();
            // Latest checkpoint wins if the same message was compacted more than once.
            $snapshots[$snapshot->upToMessageId] = $snapshot;
        }

        return $snapshots;
    }

    #[Override]
    public function flush(): void
    {
        $this->em->flush();
    }
}
