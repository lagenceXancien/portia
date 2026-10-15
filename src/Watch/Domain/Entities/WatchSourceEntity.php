<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\ValueObjects\WatchSourceKind;
use Watch\Domain\ValueObjects\WatchSourceProfile;
use Watch\Domain\ValueObjects\WatchSourceState;

#[ORM\Entity]
#[ORM\Table(name: 'watch_source')]
#[ORM\UniqueConstraint(name: 'UNIQ_WATCH_SOURCE_CANONICAL', columns: ['watch_id', 'canonical_key'])]
#[ORM\Index(columns: ['watch_id', 'state'], name: 'IDX_WATCH_SOURCE_STATE')]
class WatchSourceEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: WatchEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $watch;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchSourceKind::class)]
    private WatchSourceKind $kind;

    #[ORM\Column(type: Types::STRING, length: 2048)]
    private string $value;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'canonical_key')]
    private string $canonicalKey;

    #[ORM\Column(type: Types::FLOAT)]
    private float $reliability;

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_primary')]
    private bool $primary;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchSourceState::class)]
    private WatchSourceState $state = WatchSourceState::ACTIVE;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'last_hash', nullable: true)]
    private ?string $lastHash = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'last_fetched_at', nullable: true)]
    private ?DateTimeInterface $lastFetchedAt = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $etag = null;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'last_modified', nullable: true)]
    private ?string $lastModified = null;

    /** @var array<string,mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $metadata;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'updated_at')]
    private DateTimeInterface $updatedAt;

    /** @param array<string,mixed> $metadata */
    public function __construct(
        WatchEntity $watch,
        WatchSourceKind $kind,
        string $value,
        WatchSourceProfile $profile = new WatchSourceProfile(),
        array $metadata = [],
    ) {
        $value = trim($value);
        if ($value === '') {
            throw new InvalidArgumentException('Watch source value cannot be empty.');
        }
        $now = new DateTimeImmutable();
        $this->identifier = new Id();
        $this->watch = $watch;
        $this->kind = $kind;
        $this->value = mb_substr($value, 0, 2048);
        $this->canonicalKey = hash('sha256', $this->value);
        $this->reliability = $profile->reliability;
        $this->primary = $profile->isPrimary();
        $this->metadata = $metadata;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): Id
    {
        return $this->identifier;
    }
    public function getWatch(): WatchEntity
    {
        return $this->watch;
    }
    public function getKind(): WatchSourceKind
    {
        return $this->kind;
    }
    public function getValue(): string
    {
        return $this->value;
    }
    public function getCanonicalKey(): string
    {
        return $this->canonicalKey;
    }
    public function getReliability(): float
    {
        return $this->reliability;
    }
    public function isPrimary(): bool
    {
        return $this->primary;
    }
    public function getState(): WatchSourceState
    {
        return $this->state;
    }
    public function getLastHash(): ?string
    {
        return $this->lastHash;
    }
    public function getLastFetchedAt(): ?DateTimeInterface
    {
        return $this->lastFetchedAt;
    }
    public function getEtag(): ?string
    {
        return $this->etag;
    }
    public function getLastModified(): ?string
    {
        return $this->lastModified;
    }
    /** @return array<string,mixed> */
    public function getMetadata(): array
    {
        return $this->metadata;
    }
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function markFetched(string $hash, ?string $etag = null, ?string $lastModified = null): bool
    {
        $changed = $this->lastHash !== null && !hash_equals($this->lastHash, $hash);
        $this->lastHash = $hash;
        $this->etag = $etag === null ? null : mb_substr($etag, 0, 255);
        $this->lastModified = $lastModified === null ? null : mb_substr($lastModified, 0, 255);
        $this->lastFetchedAt = new DateTimeImmutable();
        $this->updatedAt = $this->lastFetchedAt;
        $this->state = WatchSourceState::ACTIVE;
        return $changed;
    }

    public function markError(): self
    {
        $this->state = WatchSourceState::ERROR;
        $this->updatedAt = new DateTimeImmutable();
        return $this;
    }

    public function configurePrimary(bool $primary): self
    {
        $this->primary = $primary;
        $this->updatedAt = new DateTimeImmutable();
        return $this;
    }
}
