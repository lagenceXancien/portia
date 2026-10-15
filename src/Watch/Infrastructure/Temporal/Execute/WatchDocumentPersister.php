<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use DateTimeImmutable;
use Throwable;
use Watch\Domain\Entities\WatchDocumentEntity;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchDocumentDetails;

final class WatchDocumentPersister
{
    public function __construct(
        private WatchDocumentRepositoryInterface $documents,
        private WatchSourceRepositoryInterface $sources,
    ) {
    }

    /** @param list<array<string,mixed>> $rows */
    public function persist(
        WatchEntity $watch,
        WatchRunEntity $run,
        array $rows,
    ): int {
        $persisted = 0;
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            $contentHash = (string) ($row['content_hash'] ?? '');
            if (!$this->shouldPersist($watch, $url, $contentHash)) {
                continue;
            }
            $this->documents->add(new WatchDocumentEntity(
                $watch,
                $run,
                $this->sources->findByValue($watch, $url),
                $url,
                $contentHash,
                (string) ($row['evidence_ref'] ?? ''),
                new WatchDocumentDetails(
                    is_string($row['title'] ?? null) ? $row['title'] : null,
                    is_string($row['excerpt'] ?? null) ? $row['excerpt'] : null,
                    $this->publishedAt($row['published_at'] ?? null),
                    is_array($row['metadata'] ?? null) ? $row['metadata'] : [],
                ),
            ));
            ++$persisted;
        }

        return $persisted;
    }

    private function shouldPersist(
        WatchEntity $watch,
        string $url,
        string $contentHash,
    ): bool {
        if ($url === '' || $contentHash === '') {
            return false;
        }

        return $this->documents
            ->findVersion($watch, $url, $contentHash) === null;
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
