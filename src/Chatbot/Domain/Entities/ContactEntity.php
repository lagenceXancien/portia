<?php

declare(strict_types=1);

namespace Chatbot\Domain\Entities;

use Chatbot\Domain\ValueObjects\Email;
use Chatbot\Domain\ValueObjects\ExternalId;
use Chatbot\Domain\ValueObjects\FirstName;
use Chatbot\Domain\ValueObjects\Language;
use Chatbot\Domain\ValueObjects\LastName;
use Chatbot\Domain\ValueObjects\PhoneNumber;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\CityName;
use Shared\Domain\ValueObjects\CountryCode;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\Ip;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'contact')]
#[ORM\UniqueConstraint(columns: ['chatbot_id', 'email'])]
#[ORM\HasLifecycleCallbacks]
class ContactEntity
{
    /** Number of seconds after which a contact is considered offline */
    const ONLINE_THRESHOLD = 300; // 5 minutes

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: ExternalId::class, columnPrefix: false)]
    private ExternalId $externalId;

    #[ORM\Embedded(class: FirstName::class, columnPrefix: false)]
    private FirstName $firstName;

    #[ORM\Embedded(class: LastName::class, columnPrefix: false)]
    private LastName $lastName;

    #[ORM\Embedded(class: Email::class, columnPrefix: false)]
    private Email $email;

    #[ORM\Embedded(class: PhoneNumber::class, columnPrefix: false)]
    private PhoneNumber $phoneNumber;

    /** Language of the user */
    #[ORM\Embedded(class: Language::class, columnPrefix: false)]
    private Language $language;

    #[ORM\Embedded(class: Ip::class, columnPrefix: false)]
    private Ip $ip;

    #[ORM\Column(type: Types::STRING, enumType: CountryCode::class, name: 'country_code', nullable: true)]
    private ?CountryCode $countryCode = null;

    #[ORM\Embedded(class: CityName::class, columnPrefix: false)]
    private CityName $cityName;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'external_created_at', nullable: true)]
    private ?DateTimeInterface $externalCreatedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'last_seen_at', nullable: true)]
    private ?DateTimeInterface $lastSeenAt = null;

    #[ORM\ManyToOne(targetEntity: ChatbotEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ChatbotEntity $chatbot = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: CompanyEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?CompanyEntity $company = null;

    public function __construct(
        ChatbotEntity $chatbot
    ) {
        $this->id = new Id();
        $this->externalId = new ExternalId();
        $this->firstName = new FirstName();
        $this->lastName = new LastName();
        $this->email = new Email();
        $this->phoneNumber = new PhoneNumber();
        $this->language = new Language();
        $this->ip = new Ip();
        $this->cityName = new CityName();
        $this->createdAt = new DateTimeImmutable();
        $this->chatbot = $chatbot;
        $this->workspace = $chatbot->getWorkspace();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getExternalId(): ExternalId
    {
        return $this->externalId;
    }

    public function setExternalId(ExternalId $externalId): void
    {
        $this->externalId = $externalId;
    }

    public function getFirstName(): FirstName
    {
        return $this->firstName;
    }

    public function setFirstName(FirstName $firstName): void
    {
        $this->firstName = $firstName;
    }

    public function getLastName(): LastName
    {
        return $this->lastName;
    }

    public function setLastName(LastName $lastName): void
    {
        $this->lastName = $lastName;
    }

    public function getEmail(): Email
    {
        return $this->email;
    }

    public function setEmail(Email $email): void
    {
        $this->email = $email;
    }

    public function getPhoneNumber(): PhoneNumber
    {
        return $this->phoneNumber;
    }

    public function setPhoneNumber(PhoneNumber $phoneNumber): void
    {
        $this->phoneNumber = $phoneNumber;
    }

    public function getLanguage(): Language
    {
        return $this->language;
    }

    public function setLanguage(Language $language): void
    {
        $this->language = $language;
    }

    public function getIp(): Ip
    {
        return $this->ip;
    }

    public function setIp(Ip $ip): void
    {
        $this->ip = $ip;
    }

    public function getCountryCode(): ?CountryCode
    {
        return $this->countryCode;
    }

    public function setCountryCode(?CountryCode $countryCode): void
    {
        $this->countryCode = $countryCode;
    }

    public function getCityName(): CityName
    {
        return $this->cityName;
    }

    public function setCityName(CityName $cityName): void
    {
        $this->cityName = $cityName;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getExternalCreatedAt(): ?DateTimeInterface
    {
        return $this->externalCreatedAt;
    }

    public function setExternalCreatedAt(?DateTimeInterface $externalCreatedAt): void
    {
        $this->externalCreatedAt = $externalCreatedAt;
    }

    public function getLastSeenAt(): ?DateTimeInterface
    {
        return $this->lastSeenAt;
    }

    /**
     * Update the last seen at timestamp
     * 
     * @return UserEntity
     */
    public function touch(): self
    {
        $this->lastSeenAt = new DateTime();
        return $this;
    }

    public function isOnline(): bool
    {
        return $this->lastSeenAt
            && $this->lastSeenAt->getTimestamp() >= time() - self::ONLINE_THRESHOLD;
    }

    public function getChatbot(): ?ChatbotEntity
    {
        return $this->chatbot;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getCompany(): ?CompanyEntity
    {
        return $this->company;
    }

    public function setCompany(?CompanyEntity $company): void
    {
        $this->company = $company;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
