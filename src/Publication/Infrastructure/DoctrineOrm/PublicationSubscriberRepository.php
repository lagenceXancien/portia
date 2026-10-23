<?php

declare(strict_types=1);

namespace Publication\Infrastructure\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use Publication\Domain\Entities\PublicationSiteEntity;
use Publication\Domain\Entities\PublicationSubscriberEntity;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;
use Publication\Domain\ValueObjects\SubscriberStatus;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class PublicationSubscriberRepository extends AbstractRepository implements PublicationSubscriberRepositoryInterface
{
    private const ENTITY_CLASS = PublicationSubscriberEntity::class;
    private const ALIAS = 'publicationSubscriber';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    public function add(PublicationSubscriberEntity $subscriber): static
    {
        $this->em->persist($subscriber);
        return $this;
    }

    public function ofId(Id $id): PublicationSubscriberEntity
    {
        $subscriber = $this->em->find(self::ENTITY_CLASS, $id);

        if (!$subscriber instanceof PublicationSubscriberEntity) {
            throw new RuntimeException('Publication subscriber not found');
        }

        return $subscriber;
    }

    public function byEmail(string $email, ?PublicationSiteEntity $site = null): ?PublicationSubscriberEntity
    {
        $qb = $this->query()
            ->where(self::ALIAS . '.email = :email')
            ->setParameter('email', mb_strtolower(trim($email)));

        if ($site) {
            $qb->andWhere(self::ALIAS . '.site = :siteId')
                ->setParameter('siteId', $site->getId()->getValue()->getBytes(), ParameterType::BINARY);
        }

        $result = $qb->setMaxResults(1)->getQuery()->getResult();

        return $result[0] ?? null;
    }

    public function byConfirmToken(string $token): ?PublicationSubscriberEntity
    {
        $result = $this->query()
            ->where(self::ALIAS . '.confirmToken = :token')
            ->setParameter('token', $token)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $result[0] ?? null;
    }

    public function byUnsubscribeToken(string $token): ?PublicationSubscriberEntity
    {
        $result = $this->query()
            ->where(self::ALIAS . '.unsubscribeToken = :token')
            ->setParameter('token', $token)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $result[0] ?? null;
    }

    public function filterBySite(PublicationSiteEntity|Id $site): static
    {
        $id = $site instanceof PublicationSiteEntity ? $site->getId() : $site;

        return $this->filter(static function ($qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.site = :siteId')
                ->setParameter('siteId', $id->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    public function filterByStatus(SubscriberStatus $status): static
    {
        return $this->filter(static function ($qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter('status', $status->value, Types::STRING);
        });
    }

    public function search(string $query): static
    {
        return $this->filter(static function ($qb) use ($query) {
            $qb->andWhere(self::ALIAS . '.email LIKE :search')
                ->setParameter('search', '%' . mb_strtolower(trim($query)) . '%');
        });
    }

    public function countConfirmedSince(DateTimeInterface $date): int
    {
        return (int) $this->query()
            ->select('COUNT(' . self::ALIAS . '.id.value)')
            ->where(self::ALIAS . '.confirmedAt IS NOT NULL')
            ->andWhere(self::ALIAS . '.confirmedAt >= :date')
            ->setParameter('date', $date)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countUnsubscribedSince(DateTimeInterface $date): int
    {
        return (int) $this->query()
            ->select('COUNT(' . self::ALIAS . '.id.value)')
            ->where(self::ALIAS . '.unsubscribedAt IS NOT NULL')
            ->andWhere(self::ALIAS . '.unsubscribedAt >= :date')
            ->setParameter('date', $date)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function latest(int $limit = 20): Iterator
    {
        yield from $this->filter(static function ($qb) use ($limit) {
            $qb->orderBy(self::ALIAS . '.createdAt', 'DESC')
                ->setMaxResults($limit);
        });
    }
}
