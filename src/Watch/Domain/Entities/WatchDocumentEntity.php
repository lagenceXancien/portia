<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\Traits\WatchDocumentContentState;
use Watch\Domain\Entities\Traits\WatchDocumentRetentionState;
use Watch\Domain\ValueObjects\WatchDocumentDetails;

#[ORM\Entity]
#[ORM\Table(name: 'watch_document')]
#[ORM\UniqueConstraint(
    name: 'UNIQ_WATCH_DOCUMENT_VERSION',
    columns: ['watch_id', 'canonical_url_hash', 'content_hash'],
)]
#[ORM\Index(columns: ['watch_id', 'collected_at'], name: 'IDX_WATCH_DOCUMENT_HISTORY')]
#[ORM\Index(columns: ['raw_expires_at'], name: 'IDX_WATCH_DOCUMENT_RAW_RETENTION')]
#[ORM\Index(columns: ['metadata_expires_at'], name: 'IDX_WATCH_DOCUMENT_META_RETENTION')]
#[ORM\Index(columns: ['run_id'], name: 'IDX_WATCH_DOCUMENT_RUN')]
#[ORM\Index(columns: ['source_id'], name: 'IDX_WATCH_DOCUMENT_SOURCE')]
class WatchDocumentEntity
{
    use WatchDocumentContentState;
    use WatchDocumentRetentionState;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: WatchEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $watch;

    #[ORM\ManyToOne(targetEntity: WatchRunEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchRunEntity $run;

    #[ORM\ManyToOne(targetEntity: WatchSourceEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?WatchSourceEntity $source;

    public function __construct(
        WatchEntity $watch,
        WatchRunEntity $run,
        ?WatchSourceEntity $source,
        string $url,
        string $contentHash,
        ?string $evidenceKey,
        ?WatchDocumentDetails $details = null,
    ) {
        if (!$run->getWatch()->getId()->equals($watch->getId())) {
            throw new InvalidArgumentException('Watch document run belongs to another watch.');
        }
        $details ??= new WatchDocumentDetails();
        $collectedAt = new DateTimeImmutable();
        $this->identifier = new Id();
        $this->watch = $watch;
        $this->run = $run;
        $this->source = $source;
        $this->initializeDocumentContent($url, $contentHash, $evidenceKey, $details);
        $this->initializeDocumentRetention($collectedAt, $details->metadata);
    }

    public function getId(): Id
    {
        return $this->identifier;
    }

    public function getWatch(): WatchEntity
    {
        return $this->watch;
    }

    public function getRun(): WatchRunEntity
    {
        return $this->run;
    }

    public function getSource(): ?WatchSourceEntity
    {
        return $this->source;
    }
}
