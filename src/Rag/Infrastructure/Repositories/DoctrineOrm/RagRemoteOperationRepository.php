<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Repositories\DoctrineOrm;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Rag\Domain\Entities\RagRemoteOperationEntity;
use Rag\Domain\Repositories\RagRemoteOperationRepositoryInterface;
use Rag\Domain\ValueObjects\RagOperationStatus;
use Shared\Domain\ValueObjects\Id;

final readonly class RagRemoteOperationRepository implements RagRemoteOperationRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(RagRemoteOperationEntity $operation): void
    {
        $this->em->persist($operation);
    }
    public function findForWorkspaceAndIdempotency(Id $workspaceId, string $key): ?RagRemoteOperationEntity
    {
        return $this->em->getRepository(RagRemoteOperationEntity::class)->findOneBy([
            'workspace' => $workspaceId,
            'idempotencyKey' => $key,
        ]);
    }
    public function findDueForWorkspace(Id $workspaceId, DateTimeImmutable $now, int $limit): array
    {
        if ($limit < 1 || $limit > 100) {
            return [];
        }

        // Workspace identifiers are persisted as 16-byte uuid_binary values.
        // Binding the printable 36-character Id string makes a valid queued
        // operation invisible to the worker on MySQL. Bind the underlying
        // UuidInterface with the registered Doctrine type instead.
        return $this->em->createQueryBuilder()
            ->select('operation')
            ->addSelect('COALESCE(operation.nextAttemptAt, operation.createdAt) AS HIDDEN dueAt')
            ->from(RagRemoteOperationEntity::class, 'operation')
            ->join('operation.workspace', 'workspace')
            ->leftJoin('operation.document', 'document')
            ->andWhere('workspace.id.value = :workspaceId')
            ->andWhere('(operation.status IN (:statuses) OR (operation.status = :pending AND operation.updatedAt <= :abandonedBefore) OR (operation.status IN (:terminal) AND document.activeOperationId = operation.idempotencyKey AND document.status IN (:unfinishedDocuments)))')
            ->andWhere('(operation.nextAttemptAt IS NULL OR operation.nextAttemptAt <= :now)')
            ->setParameter('workspaceId', $workspaceId->getValue(), UuidBinaryType::NAME)
            ->setParameter('statuses', [
                RagOperationStatus::PROCESSING->value,
                RagOperationStatus::RETRY_WAIT->value,
                RagOperationStatus::UNKNOWN_OUTCOME->value,
            ], ArrayParameterType::STRING)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('pending', RagOperationStatus::PENDING->value)
            ->setParameter('terminal', ['completed', 'failed'], ArrayParameterType::STRING)
            ->setParameter('unfinishedDocuments', ['pending', 'indexing', 'unknown_outcome', 'deleting'], ArrayParameterType::STRING)
            ->setParameter('abandonedBefore', $now->modify('-5 minutes'), Types::DATETIME_IMMUTABLE)
            ->orderBy('dueAt', 'ASC')
            ->addOrderBy('operation.id.value', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
