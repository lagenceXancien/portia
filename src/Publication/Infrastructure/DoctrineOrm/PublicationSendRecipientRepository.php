<?php

declare(strict_types=1);

namespace Publication\Infrastructure\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Publication\Domain\Entities\PublicationSendEntity;
use Publication\Domain\Entities\PublicationSendRecipientEntity;
use Publication\Domain\Repositories\PublicationSendRecipientRepositoryInterface;
use Publication\Domain\ValueObjects\SendRecipientStatus;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class PublicationSendRecipientRepository extends AbstractRepository implements PublicationSendRecipientRepositoryInterface
{
    private const ENTITY_CLASS = PublicationSendRecipientEntity::class;
    private const ALIAS = 'publicationSendRecipient';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    public function add(PublicationSendRecipientEntity $recipient): static
    {
        $this->em->persist($recipient);
        return $this;
    }

    public function filterBySend(PublicationSendEntity|Id $send): static
    {
        $id = $send instanceof PublicationSendEntity ? $send->getId() : $send;

        return $this->filter(static function ($qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.send = :sendId')
                ->setParameter('sendId', $id->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    public function filterByStatus(SendRecipientStatus $status): static
    {
        return $this->filter(static function ($qb) use ($status) {
            $qb->andWhere(self::ALIAS . '.status = :status')
                ->setParameter('status', $status->value, Types::STRING);
        });
    }

    public function countBySendAndStatus(PublicationSendEntity|Id $send, SendRecipientStatus $status): int
    {
        $id = $send instanceof PublicationSendEntity ? $send->getId() : $send;

        return (int) $this->query()
            ->select('COUNT(' . self::ALIAS . '.id.value)')
            ->where(self::ALIAS . '.send = :sendId')
            ->andWhere(self::ALIAS . '.status = :status')
            ->setParameter('sendId', $id->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('status', $status->value, Types::STRING)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
