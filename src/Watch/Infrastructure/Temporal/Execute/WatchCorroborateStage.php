<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Domain\Services\EvidenceStorageInterface;

final class WatchCorroborateStage
{
    public function __construct(
        private WatchStageContext $context,
        private EvidenceStorageInterface $evidence,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        $analysis = $this->context->artifact(
            $state,
            WatchPipelineStage::ANALYZE,
        );
        $signals = [];
        foreach ($this->context->rows($analysis['signals'] ?? []) as $signal) {
            $references = array_values(array_filter(
                array_map(
                    'strval',
                    is_array($signal['evidence_refs'] ?? null)
                        ? $signal['evidence_refs']
                        : [],
                ),
                fn(string $reference): bool => $reference !== ''
                    && $this->evidence->exists($reference),
            ));
            if ($references === []) {
                continue;
            }
            $signal['evidence_refs'] = $references;
            $signals[] = $signal;
        }

        return $this->context->complete(
            $state,
            WatchPipelineStage::CORROBORATE,
            ['signals' => $signals],
            ['corroborated' => count($signals)],
        );
    }
}
