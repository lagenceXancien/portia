<?php

declare(strict_types=1);

namespace Publication\Infrastructure\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Entities\PublicationSiteEntity;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\ValueObjects\PostStatus;
use Publication\Domain\ValueObjects\PostType;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class PublicationPostRepository extends AbstractRepository implements PublicationPostRepositoryInterface
{
    private const ENTITY_CLASS = PublicationPostEntity::class;
    private const ALIAS = 'publicationPost';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    public function add(PublicationPostEntity $post): static
    {
        $this->em->persist($post);
        return $this;
    }

    public function remove(PublicationPostEntity $post): static
    {
        $this->em->remove($post);
        return $this;
    }

    public function ofId(Id $id): PublicationPostEntity
    {
        $post = $this->em->find(self::ENTITY_CLASS, $id);

        if (!$post instanceof PublicationPostEntity) {
            throw new RuntimeException('Publication post not found');
        }

        return $post;
    }

    public function bySlug(string $slug): PublicationPostEntity
    {
        $result = $this->query()
            ->where(self::ALIAS . '.slug = :slug')
            ->setParameter('slug', $slug)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        $post = $result[0] ?? null;
        if (!$post instanceof PublicationPostEntity) {
            throw new RuntimeException('Publication post not found');
        }

        return $post;
    }

    public function filterBySite(PublicationSiteEntity|Id $site): static
    {
        $id = $site instanceof PublicationSiteEntity ? $site->getId() : $site;

        return $this->filter(static function ($qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.site = :siteId')
                ->setParameter('siteId', $id->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    public function filterByStatus(PostStatus $status): static
    {
        return $this->filter(static function ($qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter('status', $status->value, Types::STRING);
        });
    }

    public function filterByType(PostType $type): static
    {
        return $this->filter(static function ($qb) use ($type) {
            $qb->andWhere(self::ALIAS . '.postType = :type')
                ->setParameter('type', $type->value, Types::STRING);
        });
    }

    public function search(string $query): static
    {
        return $this->filter(static function ($qb) use ($query) {
            $qb->andWhere(
                $qb->expr()->orX(
                    self::ALIAS . '.title LIKE :search',
                    self::ALIAS . '.subtitle LIKE :search',
                    self::ALIAS . '.excerpt LIKE :search'
                )
            )->setParameter('search', '%' . $query . '%');
        });
    }

    public function scheduledDue(DateTimeInterface $date): static
    {
        return $this->filter(static function ($qb) use ($date) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->andWhere(self::ALIAS . '.scheduledAt IS NOT NULL')
                ->andWhere(self::ALIAS . '.scheduledAt <= :scheduledAt')
                ->setParameter('status', PostStatus::SCHEDULED->value, Types::STRING)
                ->setParameter('scheduledAt', $date);
        });
    }

    public function latest(int $limit = 20): Iterator
    {
        yield from $this->filter(static function ($qb) use ($limit) {
            $qb->orderBy(self::ALIAS . '.createdAt', 'DESC')
                ->setMaxResults($limit);
        });
    }

    public function latestPublished(int $limit = 20): Iterator
    {
        yield from $this->filterByStatus(PostStatus::PUBLISHED)
            ->filter(static function ($qb) use ($limit) {
                $qb->orderBy(self::ALIAS . '.publishedAt', 'DESC')
                    ->addOrderBy(self::ALIAS . '.createdAt', 'DESC')
                    ->setMaxResults($limit);
            });
    }
}
