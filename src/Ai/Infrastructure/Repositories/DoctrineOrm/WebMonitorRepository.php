<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Exceptions\WebMonitorNotFoundException;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final class WebMonitorRepository extends AbstractRepository implements WebMonitorRepositoryInterface
{
    private const ENTITY_CLASS = WebMonitorEntity::class;
    private const ALIAS = 'web_monitor';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(WebMonitorEntity $monitor): static
    {
        $this->em->persist($monitor);

        return $this;
    }

    #[Override]
    public function remove(WebMonitorEntity $monitor): static
    {
        $this->em->remove($monitor);

        return $this;
    }

    #[Override]
    public function ofId(Id $id): WebMonitorEntity
    {
        $monitor = $this->em->find(self::ENTITY_CLASS, $id);
        if ($monitor instanceof WebMonitorEntity) {
            return $monitor;
        }

        throw new WebMonitorNotFoundException($id);
    }

    #[Override]
    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this->filter(static function ($qb) use ($folder) {
            $qb->andWhere(self::ALIAS . '.folder = :folder')
                ->setParameter(':folder', $folder->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function dueActive(int $limit = 20): Iterator
    {
        $query = $this->query()
            ->andWhere(self::ALIAS . '.status = :status')
            ->andWhere(self::ALIAS . '.nextCheckAt <= :now')
            ->setParameter('status', WebMonitorEntity::STATUS_ACTIVE, Types::STRING)
            ->setParameter('now', new DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->setMaxResults(max(1, $limit))
            ->getQuery();

        foreach ($query->toIterable() as $monitor) {
            if ($monitor instanceof WebMonitorEntity) {
                yield $monitor;
            }
        }
    }
}
