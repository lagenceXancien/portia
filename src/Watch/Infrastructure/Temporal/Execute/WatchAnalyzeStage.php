<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Ai\Domain\ValueObjects\Model;
use Easy\Container\Attributes\Inject;
use Watch\Application\Intelligence\WatchIntelligencePipeline;
use Watch\Application\Intelligence\WatchPageChangeSignals;
use Watch\Domain\Intelligence\WatchIntelligencePipelineResult;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Services\EvidenceStorageInterface;

final class WatchAnalyzeStage
{
    public function __construct(
        private WatchStageContext $context,
        private EvidenceStorageInterface $evidence,
        private WatchIntelligencePipeline $intelligence,
        #[Inject('option.features.titler.model')]
        private ?string $utilityModel = null,
        private ?WatchPageChangeSignals $pageChanges = null,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        [$watch, $run] = $this->context->entities($state);
        $deduplicated = $this->context->artifact(
            $state,
            WatchPipelineStage::DEDUPLICATE,
        );
        $inputs = (new WatchDocumentInputFactory($this->evidence))->fromRows(
            $this->context->rows($deduplicated['items'] ?? []),
        );
        $result = $this->result($watch, $inputs);
        $signals = array_map(
            $this->signalRow(...),
            $result->signals,
        );
        $run->progress(WatchPipelineStage::ANALYZE, signals: count($signals));
        $this->context->flushRuns();

        return $this->context->complete(
            $state,
            WatchPipelineStage::ANALYZE,
            ['signals' => $signals],
            ['signals' => count($signals)],
            [
                'ai_requests' => $result->aiRequests,
                'ai_credits' => $result->aiCredits,
            ],
        );
    }

    /**
     * The AI's reading of what changed, or, for a watch that reports every change of its page
     * (trou n°14), the passages themselves.
     *
     * @param list<\Watch\Domain\Intelligence\WatchDocumentInput> $inputs
     */
    private function result(WatchEntity $watch, array $inputs): WatchIntelligencePipelineResult
    {
        if ($watch->reportsEveryChange() && $this->pageChanges !== null) {
            return $this->pageChanges->analyze($inputs, $watch->getOwner()?->getLanguage()->value ?? 'fr');
        }

        return $this->intelligence->analyze(
            $inputs,
            $watch->getTopic() ?? $watch->getName(),
            $this->model($watch),
            $watch->getMinConfidence(),
            $watch->getMinNovelty(),
        );
    }

    /** @return array<string,mixed> */
    private function signalRow(
        \Watch\Domain\Intelligence\CorroboratedWatchSignal $signal,
    ): array {
        return [
            'claim' => $signal->claim,
            'severity' => $signal->severity->value,
            'confidence' => $signal->confidence,
            'novelty' => $signal->novelty,
            'corroboration_count' => $signal->corroborationCount,
            'primary_official' => $signal->primaryOfficial,
            'semantic_key' => $signal->semanticKey,
            'evidence_refs' => $signal->evidenceRefs,
            'disposition' => $signal->disposition->value,
            'source_domains' => $signal->sourceDomains,
            'published_at' => $signal->publishedAt?->format(DATE_ATOM),
            'source_urls' => $signal->sourceUrls,
            'source_quote' => $signal->sourceQuote,
            'signal_type' => $signal->type->value,
            'event_date' => $signal->eventDate?->format(DATE_ATOM),
        ];
    }

    private function model(WatchEntity $watch): Model
    {
        return new Model($this->utilityModel ?: 'openrouter/openai/gpt-6-luna');
    }
}
