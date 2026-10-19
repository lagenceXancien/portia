<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Watch\Domain\ValueObjects\WatchDocumentDetails;

trait WatchDocumentContentState
{
    #[ORM\Column(type: Types::STRING, length: 2048)]
    private string $url;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'canonical_url_hash')]
    private string $canonicalUrlHash;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $title;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'content_hash')]
    private string $contentHash;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $excerpt;

    #[ORM\Column(type: Types::STRING, length: 512, name: 'evidence_key', nullable: true)]
    private ?string $evidenceKey;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'evidence_deleted_at', nullable: true)]
    private ?DateTimeInterface $evidenceDeletedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'published_at', nullable: true)]
    private ?DateTimeInterface $publishedAt;

    protected function initializeDocumentContent(
        string $url,
        string $contentHash,
        ?string $evidenceKey,
        WatchDocumentDetails $details,
    ): void {
        $url = trim($url);
        if ($url === '' || !preg_match('/^[a-f0-9]{64}$/', $contentHash)) {
            throw new InvalidArgumentException('Watch document requires a URL and SHA-256 content hash.');
        }
        $this->url = mb_substr($url, 0, 2048);
        $this->canonicalUrlHash = hash('sha256', $this->url);
        $this->contentHash = $contentHash;
        $this->evidenceKey = $evidenceKey === null ? null : mb_substr(trim($evidenceKey), 0, 512);
        $this->title = $details->title === null ? null : mb_substr(trim($details->title), 0, 255);
        $this->excerpt = $details->excerpt === null ? null : mb_substr(trim($details->excerpt), 0, 2000);
        $this->publishedAt = $details->publishedAt;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getCanonicalUrlHash(): string
    {
        return $this->canonicalUrlHash;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    public function getExcerpt(): ?string
    {
        return $this->excerpt;
    }

    public function getEvidenceKey(): ?string
    {
        return $this->evidenceKey;
    }

    public function getEvidenceDeletedAt(): ?DateTimeInterface
    {
        return $this->evidenceDeletedAt;
    }

    public function getPublishedAt(): ?DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function resummarize(?string $excerpt): self
    {
        $this->excerpt = $excerpt === null ? null : mb_substr(trim($excerpt), 0, 2000);
        return $this;
    }

    public function forgetEvidence(?DateTimeImmutable $forgottenAt = null): ?string
    {
        $key = $this->evidenceKey;
        $this->evidenceKey = null;
        $this->evidenceDeletedAt = $forgottenAt ?? new DateTimeImmutable();
        return $key;
    }
}
