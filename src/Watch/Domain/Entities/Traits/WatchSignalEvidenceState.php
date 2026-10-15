<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalType;

trait WatchSignalEvidenceState
{
    #[ORM\Column(type: Types::STRING, length: 64, name: 'semantic_key')]
    private string $semanticKey;

    /** @var non-empty-list<string> */
    #[ORM\Column(type: Types::JSON, name: 'evidence_refs')]
    private array $evidenceRefs;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON, name: 'source_domains', nullable: true)]
    private ?array $sourceDomains = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON, name: 'source_urls', nullable: true)]
    private ?array $sourceUrls = null;

    #[ORM\Column(type: Types::TEXT, name: 'source_quote', nullable: true)]
    private ?string $sourceQuote = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'published_at', nullable: true)]
    private ?DateTimeInterface $publishedAt = null;

    #[ORM\Column(
        type: Types::STRING,
        length: 32,
        name: 'signal_type',
        nullable: true,
        enumType: WatchSignalType::class,
    )]
    private ?WatchSignalType $type = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'event_date', nullable: true)]
    private ?DateTimeInterface $eventDate = null;

    protected function initializeSignalEvidence(WatchSignalEvidence $evidence): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $evidence->semanticKey)) {
            throw new InvalidArgumentException('Every signal requires valid SHA-256-backed evidence.');
        }
        $this->semanticKey = $evidence->semanticKey;
        $this->evidenceRefs = array_values(array_unique(array_map('strval', $evidence->references)));
        $this->sourceDomains = $this->normalizedDomains($evidence->sourceDomains);
        $this->sourceUrls = $this->normalizedUrls($evidence->sourceUrls);
        $this->sourceQuote = mb_substr(trim($evidence->sourceQuote), 0, 1000) ?: null;
        $this->publishedAt = $evidence->publishedAt;
        $this->type = $evidence->type;
        $this->eventDate = $evidence->eventDate;
    }

    /** @param list<string> $domains @return list<string> */
    private function normalizedDomains(array $domains): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn(mixed $domain): string => mb_strtolower(trim((string) $domain)), $domains),
            static fn(string $domain): bool => $domain !== '',
        )));
    }

    /** @param list<string> $urls @return list<string> */
    private function normalizedUrls(array $urls): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn(mixed $url): string => trim((string) $url), $urls),
            static fn(string $url): bool => $url !== '',
        )));
    }

    public function getSemanticKey(): string
    {
        return $this->semanticKey;
    }

    /** @return non-empty-list<string> */
    public function getEvidenceRefs(): array
    {
        return $this->evidenceRefs;
    }

    /** @return list<string> */
    public function getSourceDomains(): array
    {
        return $this->sourceDomains ?? [];
    }

    /** @return list<string> */
    public function getSourceUrls(): array
    {
        return $this->sourceUrls ?? [];
    }

    public function getPublishedAt(): ?DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function getSourceQuote(): ?string
    {
        return $this->sourceQuote;
    }

    public function getType(): ?WatchSignalType
    {
        return $this->type;
    }

    public function getEventDate(): ?DateTimeInterface
    {
        return $this->eventDate;
    }
}
