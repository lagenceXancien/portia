<?php

declare(strict_types=1);

namespace ClientPresentation\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationRecipientNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Override;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;

class ClientPresentationRecipientRepository extends AbstractRepository implements
    ClientPresentationRecipientRepositoryInterface
{
    private const ENTITY_CLASS = ClientPresentationRecipientEntity::class;
    private const ALIAS = 'recipient';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ClientPresentationRecipientEntity $recipient): static
    {
        $this->em->persist($recipient);
        return $this;
    }

    #[Override]
    public function remove(ClientPresentationRecipientEntity $recipient): static
    {
        $this->em->remove($recipient);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): ClientPresentationRecipientEntity
    {
        $object = $this->em->find(self::ENTITY_CLASS, $id);
        if ($object instanceof ClientPresentationRecipientEntity) {
            return $object;
        }

        throw new ClientPresentationRecipientNotFoundException($id);
    }

    #[Override]
    public function ofToken(string $token): ClientPresentationRecipientEntity
    {
        $token = trim($token);
        $object = $token === '' ? null : $this->em->getRepository(self::ENTITY_CLASS)->findOneBy([
            'tokenDigest' => ClientPresentationRecipientEntity::digestToken($token),
        ]);
        if ($object instanceof ClientPresentationRecipientEntity) {
            return $object;
        }

        throw new ClientPresentationRecipientNotFoundException($token);
    }

    #[Override]
    public function ofReviewToken(string $token, string $action): ClientPresentationRecipientEntity
    {
        $token = trim($token);
        $property = match ($action) {
            ClientPresentationEntity::REVIEW_APPROVED => 'reviewApprovedTokenDigest',
            ClientPresentationEntity::REVIEW_CHANGES_REQUESTED => 'reviewChangesTokenDigest',
            default => null,
        };

        $object = $token === '' || $property === null
            ? null
            : $this->em->getRepository(self::ENTITY_CLASS)->findOneBy([
                $property => ClientPresentationRecipientEntity::digestToken($token),
            ]);

        if ($object instanceof ClientPresentationRecipientEntity) {
            return $object;
        }

        throw new ClientPresentationRecipientNotFoundException($token);
    }

    #[Override]
    public function filterByPresentation(ClientPresentationEntity $presentation): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($presentation) {
            $qb->andWhere(self::ALIAS . '.presentation = :presentation')
                ->setParameter(':presentation', $presentation->getId()->getValue()->getBytes(), ParameterType::BINARY);
        });
    }
}
