<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use DateTimeImmutable;
use Throwable;
use Watch\Domain\Intelligence\WatchDocumentInput;
use Watch\Domain\Services\EvidenceStorageInterface;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use Watch\Domain\ValueObjects\WatchSourceProfile;

final class WatchDocumentInputFactory
{
    public function __construct(private EvidenceStorageInterface $evidence)
    {
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<WatchDocumentInput>
     */
    public function fromRows(array $rows): array
    {
        $inputs = [];
        foreach ($rows as $row) {
            if (($row['changed'] ?? false) !== true) {
                continue;
            }
            $reference = (string) ($row['evidence_ref'] ?? '');
            if ($reference === '' || !$this->evidence->exists($reference)) {
                continue;
            }
            $previousReference = is_string(
                $row['previous_evidence_ref'] ?? null,
            ) ? $row['previous_evidence_ref'] : null;
            $previous = $previousReference !== null
                && $this->evidence->exists($previousReference)
                ? $this->evidence->read($previousReference)
                : null;
            $inputs[] = new WatchDocumentInput(
                (string) $row['url'],
                $this->evidence->read($reference),
                (string) ($row['content_type'] ?? 'text/html'),
                $reference,
                new WatchSourceProfile(
                    (float) ($row['reliability'] ?? 0.5),
                    ($row['primary'] ?? false) === true
                        ? WatchSourceAuthority::PRIMARY
                        : WatchSourceAuthority::STANDARD,
                ),
                $previous,
                $this->publishedAt($row['published_at'] ?? null),
            );
        }

        return $inputs;
    }

    private function publishedAt(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }
}
