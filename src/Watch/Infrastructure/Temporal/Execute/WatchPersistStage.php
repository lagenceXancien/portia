<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

final class WatchPersistStage
{
    public function __construct(
        private WatchStageContext $context,
        private WatchDocumentPersister $documents,
        private WatchSignalPersister $signals,
        private WatchEditorialService $editorial,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        [$watch, $run] = $this->context->entities($state);
        $normalized = $this->context->artifact(
            $state,
            WatchPipelineStage::NORMALIZE,
        );
        $documentCount = $this->documents->persist(
            $watch,
            $run,
            $this->context->rows($normalized['items'] ?? []),
        );
        $corroborated = $this->context->artifact(
            $state,
            WatchPipelineStage::CORROBORATE,
        );
        $signals = $this->signals->persist(
            $watch,
            $run,
            $this->context->rows($corroborated['signals'] ?? []),
        );
        $usage = $this->editorial->enrich($watch, $run, $signals);

        return $this->context->complete(
            $state,
            WatchPipelineStage::PERSIST,
            [],
            [
                'documents_persisted' => $documentCount,
                'signals_persisted' => $signals->count,
            ],
            $usage,
        );
    }
}
