<?php

declare(strict_types=1);

namespace Publication\Infrastructure\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Iterator;
use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Entities\PublicationSendEntity;
use Publication\Domain\Repositories\PublicationSendRepositoryInterface;
use Publication\Domain\ValueObjects\SendStatus;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class PublicationSendRepository extends AbstractRepository implements PublicationSendRepositoryInterface
{
    private const ENTITY_CLASS = PublicationSendEntity::class;
    private const ALIAS = 'publicationSend';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    public function add(PublicationSendEntity $send): static
    {
        $this->em->persist($send);
        return $this;
    }

    public function ofId(Id $id): PublicationSendEntity
    {
        $send = $this->em->find(self::ENTITY_CLASS, $id);

        if (!$send instanceof PublicationSendEntity) {
            throw new RuntimeException('Publication send not found');
        }

        return $send;
    }

    public function filterByPost(PublicationPostEntity|Id $post): static
    {
        $id = $post instanceof PublicationPostEntity ? $post->getId() : $post;

        return $this->filter(static function ($qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.post = :postId')
                ->setParameter('postId', $id->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    public function filterByStatus(SendStatus $status): static
    {
        return $this->filter(static function ($qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter('status', $status->value, Types::STRING);
        });
    }

    public function dueAt(DateTimeInterface $date): static
    {
        return $this->filter(static function ($qb) use ($date) {
            $qb->andWhere(
                $qb->expr()->orX(
                    self::ALIAS . '.scheduledAt IS NULL',
                    self::ALIAS . '.scheduledAt <= :scheduledAt'
                )
            )->setParameter('scheduledAt', $date);
        });
    }

    public function latest(int $limit = 20): Iterator
    {
        yield from $this->filter(static function ($qb) use ($limit) {
            $qb->orderBy(self::ALIAS . '.createdAt', 'DESC')
                ->setMaxResults($limit);
        });
    }
}
