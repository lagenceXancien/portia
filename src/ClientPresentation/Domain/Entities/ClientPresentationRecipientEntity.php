<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;

#[ORM\Entity]
#[ORM\Table(name: 'client_presentation_recipient')]
#[ORM\UniqueConstraint(columns: ['token'], name: 'UNIQ_CLIENT_PRESENTATION_RECIPIENT_TOKEN')]
#[ORM\UniqueConstraint(columns: ['review_approved_token_digest'], name: 'UNIQ_CLIENT_PRESENTATION_REVIEW_APPROVED')]
#[ORM\UniqueConstraint(columns: ['review_changes_token_digest'], name: 'UNIQ_CLIENT_PRESENTATION_REVIEW_CHANGES')]
#[ORM\HasLifecycleCallbacks]
class ClientPresentationRecipientEntity
{
    private const REVIEW_TOKEN_TTL = '+7 days';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: ClientPresentationEntity::class)]
    #[ORM\JoinColumn(name: 'presentation_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ClientPresentationEntity $presentation;

    #[ORM\ManyToOne(targetEntity: WorkFolderContactEntity::class)]
    #[ORM\JoinColumn(name: 'contact_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?WorkFolderContactEntity $contact = null;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'name')]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'email')]
    private string $email;

    #[ORM\Column(type: Types::STRING, length: 96, name: 'token')]
    private string $tokenDigest;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'review_approved_token_digest', nullable: true)]
    private ?string $reviewApprovedTokenDigest = null;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'review_changes_token_digest', nullable: true)]
    private ?string $reviewChangesTokenDigest = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'review_token_issued_at', nullable: true)]
    private ?DateTimeInterface $reviewTokenIssuedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'review_token_expires_at', nullable: true)]
    private ?DateTimeInterface $reviewTokenExpiresAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'review_token_consumed_at', nullable: true)]
    private ?DateTimeInterface $reviewTokenConsumedAt = null;

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, name: 'review_version', options: ['default' => 1])]
    private int $reviewVersion = 1;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'sent_at', nullable: true)]
    private ?DateTimeInterface $sentAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'opened_at', nullable: true)]
    private ?DateTimeInterface $openedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /**
     * Raw capabilities only live for the request that issued them. They are
     * intentionally not mapped by Doctrine and must never be logged.
     */
    private ?string $issuedToken = null;

    public function __construct(
        ClientPresentationEntity $presentation,
        string $name,
        string $email,
        ?WorkFolderContactEntity $contact = null
    ) {
        $this->id = new Id();
        $this->presentation = $presentation;
        $this->name = trim($name) ?: trim($email);
        $this->email = trim($email);
        $this->contact = $contact;
        $this->issueToken();
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = new DateTime();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getPresentation(): ClientPresentationEntity
    {
        return $this->presentation;
    }

    public function getContact(): ?WorkFolderContactEntity
    {
        return $this->contact;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function issueToken(): string
    {
        $token = self::randomToken();
        $this->tokenDigest = self::digestToken($token);
        $this->issuedToken = $token;

        return $token;
    }

    public function getIssuedToken(): ?string
    {
        return $this->issuedToken;
    }

    public function matchesToken(string $token): bool
    {
        $token = trim($token);

        return $token !== '' && hash_equals($this->tokenDigest, self::digestToken($token));
    }

    public static function digestToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @return array{approved:string,changes_requested:string}
     */
    public function issueReviewTokens(?DateTimeInterface $requestedExpiry = null): array
    {
        $now = new DateTimeImmutable();
        $expiresAt = $now->modify(self::REVIEW_TOKEN_TTL);

        if ($requestedExpiry && $requestedExpiry < $expiresAt) {
            $expiresAt = DateTimeImmutable::createFromInterface($requestedExpiry);
        }

        $presentationExpiry = $this->presentation->getExpiresAt();
        if ($presentationExpiry && $presentationExpiry < $expiresAt) {
            $expiresAt = DateTimeImmutable::createFromInterface($presentationExpiry);
        }

        $approved = self::randomToken();
        $changesRequested = self::randomToken();

        $this->reviewApprovedTokenDigest = self::digestToken($approved);
        $this->reviewChangesTokenDigest = self::digestToken($changesRequested);
        $this->reviewTokenIssuedAt = $now;
        $this->reviewTokenExpiresAt = $expiresAt;
        $this->reviewTokenConsumedAt = null;

        return [
            ClientPresentationEntity::REVIEW_APPROVED => $approved,
            ClientPresentationEntity::REVIEW_CHANGES_REQUESTED => $changesRequested,
        ];
    }

    public function matchesReviewToken(
        string $token,
        string $action,
        ?DateTimeInterface $at = null
    ): bool {
        $token = trim($token);
        $at ??= new DateTimeImmutable();

        if (
            $token === ''
            || $this->reviewTokenConsumedAt !== null
            || $this->reviewTokenExpiresAt === null
            || $this->reviewTokenExpiresAt <= $at
        ) {
            return false;
        }

        $digest = match ($action) {
            ClientPresentationEntity::REVIEW_APPROVED => $this->reviewApprovedTokenDigest,
            ClientPresentationEntity::REVIEW_CHANGES_REQUESTED => $this->reviewChangesTokenDigest,
            default => null,
        };

        return $digest !== null && hash_equals($digest, self::digestToken($token));
    }

    public function consumeReviewToken(
        string $token,
        string $action,
        ?DateTimeInterface $at = null
    ): bool {
        $at ??= new DateTimeImmutable();
        if (!$this->matchesReviewToken($token, $action, $at)) {
            return false;
        }

        // A review request is a single decision. Consuming either capability
        // atomically invalidates the pair and prevents an opposite replay.
        $this->reviewTokenConsumedAt = DateTimeImmutable::createFromInterface($at);

        return true;
    }

    public function getReviewTokenExpiresAt(): ?DateTimeInterface
    {
        return $this->reviewTokenExpiresAt;
    }

    public function getReviewTokenIssuedAt(): ?DateTimeInterface
    {
        return $this->reviewTokenIssuedAt;
    }

    public function getReviewTokenConsumedAt(): ?DateTimeInterface
    {
        return $this->reviewTokenConsumedAt;
    }

    public function getReviewVersion(): int
    {
        return $this->reviewVersion;
    }

    public function markSent(): self
    {
        $this->sentAt = new DateTimeImmutable();
        return $this;
    }

    public function markOpened(): self
    {
        $this->openedAt ??= new DateTimeImmutable();
        return $this;
    }

    public function getSentAt(): ?DateTimeInterface
    {
        return $this->sentAt;
    }

    public function getOpenedAt(): ?DateTimeInterface
    {
        return $this->openedAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }

    private static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
