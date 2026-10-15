<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

trait WatchDocumentRetentionState
{
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'collected_at')]
    private DateTimeInterface $collectedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'raw_expires_at')]
    private DateTimeInterface $rawExpiresAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'metadata_expires_at')]
    private DateTimeInterface $metadataExpiresAt;

    /** @var array<string,mixed> */
    #[ORM\Column(type: Types::JSON)]
    private array $metadata;

    /** @param array<string,mixed> $metadata */
    protected function initializeDocumentRetention(DateTimeImmutable $collectedAt, array $metadata): void
    {
        $this->collectedAt = $collectedAt;
        $this->rawExpiresAt = $collectedAt->add(new DateInterval('P90D'));
        $this->metadataExpiresAt = $collectedAt->add(new DateInterval('P24M'));
        $this->metadata = $metadata;
    }

    public function getCollectedAt(): DateTimeInterface
    {
        return $this->collectedAt;
    }

    public function getRawExpiresAt(): DateTimeInterface
    {
        return $this->rawExpiresAt;
    }

    public function getMetadataExpiresAt(): DateTimeInterface
    {
        return $this->metadataExpiresAt;
    }

    /** @return array<string,mixed> */
    public function getMetadata(): array
    {
        return $this->metadata;
    }
}
