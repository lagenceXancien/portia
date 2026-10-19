<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\GenerationFeedbackEntity;
use Ai\Domain\ValueObjects\GenerationFeedbackSentiment;
use Ai\Domain\ValueObjects\GenerationFeedbackStatus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

final class GenerationFeedbackRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(GenerationFeedbackEntity $feedback): void
    {
        $this->entityManager->persist($feedback);
    }

    public function flush(): void
    {
        $this->entityManager->flush();
    }

    public function ofId(Id $identifier): ?GenerationFeedbackEntity
    {
        $feedback = $this->entityManager->find(GenerationFeedbackEntity::class, $identifier);
        return $feedback instanceof GenerationFeedbackEntity ? $feedback : null;
    }

    public function forItemAndUser(
        AbstractLibraryItemEntity $item,
        UserEntity $user,
    ): ?GenerationFeedbackEntity {
        return $this->entityManager->getRepository(GenerationFeedbackEntity::class)
            ->findOneBy(['libraryItem' => $item, 'user' => $user]);
    }

    /** @return list<GenerationFeedbackEntity> */
    public function listForTriage(
        ?GenerationFeedbackStatus $status,
        ?GenerationFeedbackSentiment $sentiment,
        ?string $query,
        int $limit,
        int $offset,
    ): array {
        $queryBuilder = $this->triageQuery($status, $sentiment, $query)
            ->select('feedback', 'item', 'workspace', 'author', 'assignee')
            ->orderBy('feedback.updatedAt', 'DESC')
            ->addOrderBy('feedback.identifier.value', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, min(100, $limit)));

        return array_values($queryBuilder->getQuery()->getResult());
    }

    public function countForTriage(
        ?GenerationFeedbackStatus $status,
        ?GenerationFeedbackSentiment $sentiment,
        ?string $query,
    ): int {
        return (int) $this->triageQuery($status, $sentiment, $query)
            ->select('COUNT(feedback.identifier.value)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return array<string,int>
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public function statusSummary(): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('feedback.status AS status', 'COUNT(feedback.identifier.value) AS total')
            ->from(GenerationFeedbackEntity::class, 'feedback')
            ->groupBy('feedback.status')
            ->getQuery()
            ->getArrayResult();

        $summary = array_fill_keys(array_map(
            static fn(GenerationFeedbackStatus $status): string => $status->value,
            GenerationFeedbackStatus::cases()
        ), 0);

        foreach ($rows as $row) {
            $key = $row['status'] instanceof GenerationFeedbackStatus
                ? $row['status']->value
                : (string) $row['status'];
            $summary[$key] = (int) $row['total'];
        }

        return $summary;
    }

    private function triageQuery(
        ?GenerationFeedbackStatus $status,
        ?GenerationFeedbackSentiment $sentiment,
        ?string $query,
    ): QueryBuilder {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->from(GenerationFeedbackEntity::class, 'feedback')
            ->join('feedback.libraryItem', 'item')
            ->join('feedback.workspace', 'workspace')
            ->join('feedback.user', 'author')
            ->leftJoin('feedback.assignee', 'assignee');

        if ($status !== null) {
            $queryBuilder->andWhere('feedback.status = :status')->setParameter('status', $status);
        }
        if ($sentiment !== null) {
            $queryBuilder->andWhere('feedback.sentiment = :sentiment')->setParameter('sentiment', $sentiment);
        }

        $query = trim((string) $query);
        if ($query !== '') {
            $queryBuilder->andWhere(
                'LOWER(feedback.comment) LIKE :query'
                . ' OR LOWER(feedback.model) LIKE :query'
                . ' OR LOWER(feedback.errorCode) LIKE :query'
                . ' OR LOWER(author.email.value) LIKE :query'
            )->setParameter('query', '%' . mb_strtolower($query) . '%');
        }

        return $queryBuilder;
    }
}
