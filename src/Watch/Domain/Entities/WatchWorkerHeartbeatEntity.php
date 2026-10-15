<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'watch_worker_heartbeat')]
#[ORM\UniqueConstraint(columns: ['worker_name'], name: 'UNIQ_WATCH_WORKER_NAME')]
#[ORM\Index(columns: ['last_seen_at'], name: 'IDX_WATCH_WORKER_LAST_SEEN')]
final class WatchWorkerHeartbeatEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\Column(type: Types::STRING, length: 96, name: 'worker_name')]
    private string $workerName;

    #[ORM\Column(type: Types::STRING, length: 128, name: 'task_queue')]
    private string $taskQueue;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $status;

    /** @var array<string,string|int|float|bool|null> */
    #[ORM\Column(type: Types::JSON)]
    private array $metadata = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'last_seen_at')]
    private DateTimeInterface $lastSeenAt;

    /** @param array<string,string|int|float|bool|null> $metadata */
    public function __construct(
        string $workerName,
        string $taskQueue,
        string $status = 'starting',
        array $metadata = [],
    ) {
        $this->identifier = new Id();
        $this->workerName = mb_substr(trim($workerName) ?: 'watch-worker', 0, 96);
        $this->beat($taskQueue, $status, $metadata);
    }

    public function getId(): Id
    {
        return $this->identifier;
    }
    public function getWorkerName(): string
    {
        return $this->workerName;
    }
    public function getTaskQueue(): string
    {
        return $this->taskQueue;
    }
    public function getStatus(): string
    {
        return $this->status;
    }
    /** @return array<string,string|int|float|bool|null> */
    public function getMetadata(): array
    {
        return $this->metadata;
    }
    public function getLastSeenAt(): DateTimeInterface
    {
        return $this->lastSeenAt;
    }

    /** @param array<string,string|int|float|bool|null> $metadata */
    public function beat(string $taskQueue, string $status, array $metadata = []): self
    {
        $this->taskQueue = mb_substr(trim($taskQueue) ?: 'avatawork-watch-v1', 0, 128);
        $this->status = in_array($status, ['starting', 'healthy', 'error', 'stopped'], true) ? $status : 'error';
        $this->metadata = array_intersect_key($metadata, array_flip(['pid', 'stage', 'error_code', 'version']));
        $this->lastSeenAt = new DateTimeImmutable();
        return $this;
    }
}
