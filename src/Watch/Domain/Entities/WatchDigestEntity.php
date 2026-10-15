<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\ValueObjects\WatchDeliveryStatus;

#[ORM\Entity]
#[ORM\Table(name: 'watch_digest')]
#[ORM\UniqueConstraint(name: 'UNIQ_WATCH_DIGEST_WINDOW', columns: ['watch_id', 'window_start', 'window_end'])]
#[ORM\Index(columns: ['status', 'scheduled_at'], name: 'IDX_WATCH_DIGEST_DELIVERY')]
class WatchDigestEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: WatchEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $watch;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'window_start')]
    private DateTimeInterface $windowStart;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'window_end')]
    private DateTimeInterface $windowEnd;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'scheduled_at')]
    private DateTimeInterface $scheduledAt;

    #[ORM\Column(type: Types::STRING, length: 64)]
    private string $timezone;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchDeliveryStatus::class)]
    private WatchDeliveryStatus $status = WatchDeliveryStatus::PENDING;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    /** @var non-empty-list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $channels;

    /** @var array<string,array<string,mixed>> */
    #[ORM\Column(type: Types::JSON, name: 'delivery_state')]
    private array $deliveryState = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON, name: 'signal_ids')]
    private array $signalIds = [];

    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    private ?string $checksum = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'delivered_at', nullable: true)]
    private ?DateTimeInterface $deliveredAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(
        WatchEntity $watch,
        DateTimeImmutable $windowStart,
        DateTimeImmutable $windowEnd,
        DateTimeImmutable $scheduledAt,
        string $timezone,
        array $channels = ['internal', 'email'],
    ) {
        if ($windowEnd <= $windowStart || $channels === []) {
            throw new InvalidArgumentException('Digest window end must be after its start.');
        }
        $this->identifier = new Id();
        $this->watch = $watch;
        $this->windowStart = $windowStart;
        $this->windowEnd = $windowEnd;
        $this->scheduledAt = $scheduledAt;
        $this->timezone = trim($timezone) ?: 'UTC';
        $this->channels = array_values(array_unique(array_map('strval', $channels)));
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->identifier;
    }
    public function getWatch(): WatchEntity
    {
        return $this->watch;
    }
    public function getStatus(): WatchDeliveryStatus
    {
        return $this->status;
    }
    public function getWindowStart(): DateTimeInterface
    {
        return $this->windowStart;
    }
    public function getWindowEnd(): DateTimeInterface
    {
        return $this->windowEnd;
    }
    public function getScheduledAt(): DateTimeInterface
    {
        return $this->scheduledAt;
    }
    public function getTimezone(): string
    {
        return $this->timezone;
    }
    public function getChecksum(): ?string
    {
        return $this->checksum;
    }
    public function getSummary(): ?string
    {
        return $this->summary;
    }
    public function getDeliveredAt(): ?DateTimeInterface
    {
        return $this->deliveredAt;
    }
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
    /** @return non-empty-list<string> */
    public function getChannels(): array
    {
        return $this->channels;
    }
    /** @return array<string,array<string,mixed>> */
    public function getDeliveryState(): array
    {
        return $this->deliveryState;
    }
    /** @return list<string> */
    public function getSignalIds(): array
    {
        return $this->signalIds;
    }

    /** @param list<string> $signalIds */
    public function render(string $summary, array $signalIds): self
    {
        $this->summary = trim($summary);
        $this->signalIds = array_values(array_unique(array_map('strval', $signalIds)));
        $this->checksum = hash('sha256', json_encode([$this->summary, $this->signalIds], JSON_THROW_ON_ERROR));
        return $this;
    }

    public function markDelivered(): self
    {
        $this->status = WatchDeliveryStatus::DELIVERED;
        $this->deliveredAt = new DateTimeImmutable();
        return $this;
    }

    /** @param array<string,mixed> $state */
    public function recordDelivery(string $channel, array $state, bool $delivered): self
    {
        if (!in_array($channel, $this->channels, true)) {
            throw new InvalidArgumentException('Unknown digest delivery channel.');
        }
        $this->deliveryState[$channel] = $state + ['delivered' => $delivered];
        $deliveredChannels = array_filter(
            $this->deliveryState,
            static fn(array $item): bool => ($item['delivered'] ?? false) === true,
        );
        if (count($deliveredChannels) === count($this->channels)) {
            $this->status = WatchDeliveryStatus::DELIVERED;
            $this->deliveredAt = new DateTimeImmutable();
            return $this;
        }
        if (!$delivered) {
            $this->status = WatchDeliveryStatus::FAILED;
            return $this;
        }
        $this->status = WatchDeliveryStatus::DELIVERING;
        return $this;
    }

    public function isDeliveredTo(string $channel): bool
    {
        return ($this->deliveryState[$channel]['delivered'] ?? false) === true;
    }
}
