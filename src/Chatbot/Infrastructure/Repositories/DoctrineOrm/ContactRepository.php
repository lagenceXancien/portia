<?php

declare(strict_types=1);

namespace Chatbot\Infrastructure\Repositories\DoctrineOrm;

use Doctrine\DBAL\ParameterType;
use Chatbot\Domain\Entities\ChatbotEntity;
use Chatbot\Domain\Entities\ContactEntity;
use Chatbot\Domain\Exceptions\ContactNotFoundException;
use Chatbot\Domain\Repositories\ContactRepositoryInterface;
use Chatbot\Domain\ValueObjects\Email;
use Chatbot\Domain\ValueObjects\ExternalId;
use Chatbot\Domain\ValueObjects\Status;
use Chatbot\Domain\ValueObjects\SortParameter;
use DateTime;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use DomainException;
use Override;
use Shared\Domain\ValueObjects\CountryCode;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Repositories\DoctrineOrm\AbstractRepository;
use Traversable;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\Entities\UserEntity;

class ContactRepository extends AbstractRepository implements
    ContactRepositoryInterface
{
    private const ENTITY_CLASS = ContactEntity::class;
    private ?SortParameter $sortParameter = null;
    private const ALIAS = 'contact';
    private const BOT_ALIAS = 'contact_bot';

    public function __construct(EntityManagerInterface $em)
    {
        parent::__construct($em, self::ENTITY_CLASS, self::ALIAS);
    }

    #[Override]
    public function add(ContactEntity $contact): static
    {
        $this->em->persist($contact);
        return $this;
    }

    #[Override]
    public function remove(ContactEntity $contact): static
    {
        $this->em->remove($contact);
        return $this;
    }

    #[Override]
    public function ofId(Id $id): ContactEntity
    {
        $object = $this->query()
            ->andWhere(self::ALIAS . '.id.value = :id')
            ->setParameter('id', $id->getValue()->getBytes(), Types::BINARY)
            ->getQuery()
            ->getOneOrNullResult();

        if ($object instanceof ContactEntity) {
            return $object;
        }

        throw new ContactNotFoundException($id);
    }

    #[Override]
    public function ofEmail(Email $email): ContactEntity
    {
        try {
            $object = $this->query()
                ->andWhere(self::ALIAS . '.email.value = :email')
                ->setParameter(':email', $email->value)
                ->getQuery()
                ->getSingleResult();
        } catch (NoResultException) {
            throw new ContactNotFoundException($email);
        } catch (NonUniqueResultException) {
            throw new DomainException('More than one result found');
        }

        return $object;
    }

    #[Override]
    public function ofExternalId(ExternalId $externalId): ContactEntity
    {
        if ($externalId->value === null || $externalId->value === '') {
            throw new ContactNotFoundException($externalId);
        }

        try {
            $object = $this->query()
                ->andWhere(self::ALIAS . '.externalId.value = :externalId')
                ->setParameter(':externalId', $externalId->value, Types::STRING)
                ->getQuery()
                ->getSingleResult();
        } catch (NoResultException) {
            throw new ContactNotFoundException($externalId);
        } catch (NonUniqueResultException) {
            throw new DomainException('More than one result found');
        }

        return $object;
    }

    #[Override]
    public function filterByChatbot(Id|ChatbotEntity $bot): static
    {
        $id = $bot instanceof ChatbotEntity
            ? $bot->getId()
            : $bot;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.chatbot = :chatbot')
                ->setParameter(
                    ':chatbot',
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function filterByUser(Id|UserEntity $user): static
    {
        $id = $user instanceof UserEntity
            ? $user->getId()
            : $user;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->leftJoin(self::ALIAS . '.chatbot', self::BOT_ALIAS)
                ->andWhere(self::BOT_ALIAS . '.user = :user')
                ->setParameter(':user', $id->getValue()->getBytes(), ParameterType::BINARY);
        });
    }

    #[Override]
    public function filterByWorkspace(Id|WorkspaceEntity $workspace): static
    {
        $id = $workspace instanceof WorkspaceEntity
            ? $workspace->getId()
            : $workspace;

        return $this->filter(static function (QueryBuilder $qb) use ($id) {
            $qb->andWhere(self::ALIAS . '.workspace = :workspace')
                ->setParameter(
                    ':workspace',
                    $id->getValue()->getBytes(),
                    Types::STRING
                );
        });
    }

    #[Override]
    public function filterByStatus(Status $status): static
    {
        if ($status === Status::ONLINE) {
            return $this->filter(static function (QueryBuilder $qb) {
                $qb->andWhere(self::ALIAS . '.lastSeenAt >= :lastSeenAt')
                    ->setParameter(
                        ':lastSeenAt',
                        new DateTime(sprintf('-%d seconds', ContactEntity::ONLINE_THRESHOLD)),
                        Types::DATETIME_MUTABLE
                    );
            });
        }

        if ($status === Status::AWAY) {
            return $this->filter(static function (QueryBuilder $qb) {
                $qb->andWhere(
                    $qb->expr()->andX(
                        $qb->expr()->orX(
                            self::ALIAS . '.lastSeenAt IS NULL',
                            self::ALIAS . '.lastSeenAt < :lastSeenAt'
                        )
                    )
                )
                    ->setParameter(
                        ':lastSeenAt',
                        new DateTime(sprintf('-%d seconds', ContactEntity::ONLINE_THRESHOLD)),
                        Types::DATETIME_MUTABLE
                    );
            });
        }

        throw new DomainException('Invalid status');
    }

    #[Override]
    public function filterByCountryCode(CountryCode $countryCode): static
    {
        return $this->filter(static function (QueryBuilder $qb) use ($countryCode) {
            $qb->andWhere(self::ALIAS . '.countryCode = :countryCode')
                ->setParameter(':countryCode', $countryCode->value, Types::STRING);
        });
    }

    #[Override]
    public function search(string $query): static
    {
        return $this->filter(
            static function (QueryBuilder $qb) use ($query) {
                $qb->andWhere(
                    $qb->expr()->orX(
                        self::ALIAS . '.firstName.value LIKE :search',
                        self::ALIAS . '.lastName.value LIKE :search',
                        self::ALIAS . '.email.value LIKE :search'
                    )
                )->setParameter('search', $query . '%');
            }
        );
    }

    #[Override]
    public function sort(SortDirection $dir, ?SortParameter $param = null): static
    {
        $cloned = $this->doSort($dir, $this->getSortKey($param));
        $cloned->sortParameter = $param;

        return $cloned;
    }

    #[Override]
    public function startingAfter(ContactEntity $cursor): Traversable
    {
        return $this->doStartingAfter(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    #[Override]
    public function endingBefore(ContactEntity $cursor): Traversable
    {
        return $this->doEndingBefore(
            $cursor->getId(),
            $this->getCompareValue($cursor)
        );
    }

    /**
     * Returns the sort key based on the given SortParameter.
     *
     * @param SortParameter $param The sort parameter.
     * @return null|string The sort key or null if the sort parameter is not 
     * recognized.
     */
    private function getSortKey(
        ?SortParameter $param
    ): ?string {
        return match ($param) {
            SortParameter::ID => 'id.value',
            SortParameter::CREATED_AT => 'createdAt',
            SortParameter::UPDATED_AT => 'updatedAt',
            SortParameter::LAST_SEEN_AT => 'lastSeenAt',
            default => null
        };
    }

    /**
     * Returns the compare value based on the current sort parameter 
     * and the given ContactEntity.
     *
     * @param ContactEntity $cursor The contact entity to compare.
     * @return null|string|DateTimeInterface The compare value or null if the 
     * sort parameter is not recognized.
     */
    private function getCompareValue(
        ContactEntity $cursor
    ): null|string|DateTimeInterface {
        return match ($this->sortParameter) {
            SortParameter::ID => $cursor->getId()->getValue()->getBytes(),
            SortParameter::CREATED_AT => $cursor->getCreatedAt(),
            SortParameter::UPDATED_AT => $cursor->getUpdatedAt(),
            SortParameter::LAST_SEEN_AT => $cursor->getLastSeenAt(),
            default => null
        };
    }
}
