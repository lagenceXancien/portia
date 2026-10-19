<?php

declare(strict_types=1);

namespace Watch\Domain\Repositories;

use DateTimeInterface;
use Iterator;
use Shared\Domain\Repositories\RepositoryInterface;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchDocumentEntity;

interface WatchDocumentRepositoryInterface extends RepositoryInterface
{
    public function add(WatchDocumentEntity $document): static;
    public function latestByUrl(WatchEntity $watch, string $url): ?WatchDocumentEntity;
    public function filterByWatch(WatchEntity $watch): static;
    public function findVersion(WatchEntity $watch, string $url, string $contentHash): ?WatchDocumentEntity;
    /** @return Iterator<WatchDocumentEntity> */
    public function evidenceExpiredBefore(DateTimeInterface $before, int $limit = 100): Iterator;
    /** @return Iterator<WatchDocumentEntity> documents whose raw content is still readable */
    public function withEvidence(int $limit = 100): Iterator;
    public function purgeMetadataExpiredBefore(DateTimeInterface $before, int $limit = 100): int;
}
