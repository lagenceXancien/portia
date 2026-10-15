<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Domain\Entities\SharePointWriteConfirmationEntity;
use Microsoft\Domain\Repositories\SharePointWriteConfirmationRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

final class SharePointWriteConfirmationRepository implements SharePointWriteConfirmationRepositoryInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }
    public function add(SharePointWriteConfirmationEntity $confirmation): void
    {
        $this->em->persist($confirmation);
    }
    public function lockForWorkspaceAndTokenHash(Id $workspaceId, string $tokenHash): ?SharePointWriteConfirmationEntity
    {
        $result = $this->em->createQueryBuilder()
            ->select('confirmation')
            ->from(SharePointWriteConfirmationEntity::class, 'confirmation')
            ->andWhere('confirmation.workspace = :workspace')
            ->andWhere('confirmation.tokenHash = :token')
            ->setParameter('workspace', $workspaceId)
            ->setParameter('token', $tokenHash)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
        return $result instanceof SharePointWriteConfirmationEntity ? $result : null;
    }
}
