<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Ai\Domain\Entities\WebIngestionJobEntity;
use Ai\Domain\Exceptions\WebIngestionJobNotFoundException;
use Ai\Domain\Repositories\WebIngestionJobRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class WebIngestionJobRepository extends AbstractRepository implements WebIngestionJobRepositoryInterface
{
    private const ENTITY_CLASS = WebIngestionJobEntity::class;
    private const ALIAS = 'web_ingestion_job';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WebIngestionJobEntity $job): static
    {
        $this->em->persist($job);

        return $this;
    }

    #[Override]
    public function remove(WebIngestionJobEntity $job): static
    {
        $this->em->remove($job);

        return $this;
    }

    #[Override]
    public function ofId(Id $id): WebIngestionJobEntity
    {
        $job = $this->em->find(self::ENTITY_CLASS, $id);
        if ($job instanceof WebIngestionJobEntity) {
            return $job;
        }

        throw new WebIngestionJobNotFoundException($id);
    }

    #[Override]
    public function ofCreditReservationId(
        string $reservationId,
    ): ?WebIngestionJobEntity {
        $job = $this->em->getRepository(self::ENTITY_CLASS)->findOneBy([
            'creditReservationId' => $reservationId,
        ]);

        return $job instanceof WebIngestionJobEntity ? $job : null;
    }

    #[Override]
    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($folder) {
            $qb->andWhere(self::ALIAS . '.folder = :folder')
                ->setParameter(':folder', $folder->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }
}
