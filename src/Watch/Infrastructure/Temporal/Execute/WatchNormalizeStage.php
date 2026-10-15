<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Application\Intelligence\WatchContentNormalizer;
use Watch\Domain\Services\EvidenceStorageInterface;

final class WatchNormalizeStage
{
    public function __construct(
        private WatchStageContext $context,
        private EvidenceStorageInterface $evidence,
        private WatchContentNormalizer $normalizer,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        $collected = $this->context->artifact(
            $state,
            WatchPipelineStage::COLLECT,
        );
        $items = [];
        $insubstantial = 0;
        foreach ($this->context->rows($collected['items'] ?? []) as $row) {
            $reference = (string) ($row['evidence_ref'] ?? '');
            if ($reference === '' || !$this->evidence->exists($reference)) {
                continue;
            }
            $normalized = $this->normalizer->normalize(
                $this->evidence->read($reference),
                (string) ($row['content_type'] ?? 'text/html'),
            );
            if (!$normalized->substantiatesAClaim()) {
                ++$insubstantial;
                continue;
            }
            $items[] = $row + [
                'content_hash' => $normalized->contentHash,
                'excerpt' => $normalized->excerpt,
                'word_count' => $normalized->wordCount,
            ];
        }

        return $this->context->complete(
            $state,
            WatchPipelineStage::NORMALIZE,
            ['items' => $items],
            [
                'normalized' => count($items),
                'insubstantial' => $insubstantial,
            ],
        );
    }
}
