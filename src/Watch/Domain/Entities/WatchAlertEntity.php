<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\ValueObjects\WatchDeliveryStatus;

#[ORM\Entity]
#[ORM\Table(name: 'watch_alert')]
#[ORM\UniqueConstraint(name: 'UNIQ_WATCH_ALERT_SIGNAL', columns: ['signal_id'])]
#[ORM\Index(columns: ['watch_id', 'created_at'], name: 'IDX_WATCH_ALERT_HISTORY')]
#[ORM\Index(columns: ['watch_id', 'semantic_key'], name: 'IDX_WATCH_ALERT_SEMANTIC')]
#[ORM\Index(columns: ['status', 'created_at'], name: 'IDX_WATCH_ALERT_DELIVERY')]
#[ORM\Index(columns: ['dedup_until'], name: 'IDX_WATCH_ALERT_DEDUP')]
class WatchAlertEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: WatchEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $watch;

    #[ORM\OneToOne(targetEntity: WatchSignalEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchSignalEntity $signal;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'semantic_key')]
    private string $semanticKey;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchDeliveryStatus::class)]
    private WatchDeliveryStatus $status = WatchDeliveryStatus::PENDING;

    /** @var non-empty-list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $channels;

    /** @var array<string,array<string,mixed>> */
    #[ORM\Column(type: Types::JSON, name: 'delivery_state')]
    private array $deliveryState = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'dedup_until')]
    private DateTimeInterface $dedupUntil;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'delivered_at', nullable: true)]
    private ?DateTimeInterface $deliveredAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'acknowledged_at', nullable: true)]
    private ?DateTimeInterface $acknowledgedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /** @param list<string> $channels */
    public function __construct(WatchEntity $watch, WatchSignalEntity $signal, array $channels = ['internal', 'email'])
    {
        if ($channels === [] || !$signal->getWatch()->getId()->equals($watch->getId())) {
            throw new InvalidArgumentException('Alert must belong to its signal watch and have at least one channel.');
        }
        $now = new DateTimeImmutable();
        $this->identifier = new Id();
        $this->watch = $watch;
        $this->signal = $signal;
        $this->semanticKey = $signal->getSemanticKey();
        $this->channels = array_values(array_unique(array_map('strval', $channels)));
        $this->dedupUntil = $now->add(new DateInterval('P7D'));
        $this->createdAt = $now;
    }

    public function getId(): Id
    {
        return $this->identifier;
    }
    public function getWatch(): WatchEntity
    {
        return $this->watch;
    }
    public function getSignal(): WatchSignalEntity
    {
        return $this->signal;
    }
    public function getStatus(): WatchDeliveryStatus
    {
        return $this->status;
    }
    public function getSemanticKey(): string
    {
        return $this->semanticKey;
    }
    public function getDedupUntil(): DateTimeInterface
    {
        return $this->dedupUntil;
    }
    public function getDeliveredAt(): ?DateTimeInterface
    {
        return $this->deliveredAt;
    }
    public function getAcknowledgedAt(): ?DateTimeInterface
    {
        return $this->acknowledgedAt;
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

    /** @param array<string,mixed> $state */
    public function recordDelivery(string $channel, array $state, bool $delivered): self
    {
        if (!in_array($channel, $this->channels, true)) {
            throw new InvalidArgumentException('Unknown alert delivery channel.');
        }
        $this->deliveryState[$channel] = $state + ['delivered' => $delivered];
        $deliveredChannels = array_filter(
            $this->deliveryState,
            static fn(array $item): bool => ($item['delivered'] ?? false) === true,
        );
        if (count($deliveredChannels) === count($this->channels)) {
            $this->status = $this->acknowledgedAt === null
                ? WatchDeliveryStatus::DELIVERED
                : WatchDeliveryStatus::ACKNOWLEDGED;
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

    public function acknowledge(): self
    {
        $this->acknowledgedAt ??= new DateTimeImmutable();
        if ($this->status === WatchDeliveryStatus::DELIVERED) {
            $this->status = WatchDeliveryStatus::ACKNOWLEDGED;
        }
        return $this;
    }
}
