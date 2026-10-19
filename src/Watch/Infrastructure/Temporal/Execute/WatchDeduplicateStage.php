<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;

final class WatchDeduplicateStage
{
    public function __construct(
        private WatchStageContext $context,
        private WatchDocumentRepositoryInterface $documents,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        [$watch] = $this->context->entities($state);
        $normalized = $this->context->artifact(
            $state,
            WatchPipelineStage::NORMALIZE,
        );
        $items = [];
        foreach ($this->context->rows($normalized['items'] ?? []) as $row) {
            $url = (string) ($row['url'] ?? '');
            $latest = $url === ''
                ? null
                : $this->documents->latestByUrl($watch, $url);
            $row['previous_evidence_ref'] = $latest?->getEvidenceKey();
            $contentHash = (string) ($row['content_hash'] ?? '');
            $row['changed'] = $latest === null
                || !hash_equals($latest->getContentHash(), $contentHash);
            $items[] = $row;
        }
        $changed = count(array_filter(
            $items,
            static fn(array $row): bool => $row['changed'] === true,
        ));

        return $this->context->complete(
            $state,
            WatchPipelineStage::DEDUPLICATE,
            ['items' => $items],
            ['changed' => $changed],
        );
    }
}
