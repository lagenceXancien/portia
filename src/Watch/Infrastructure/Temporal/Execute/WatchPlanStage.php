<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Domain\Entities\WatchSourceEntity;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchSourceKind;
use Watch\Domain\ValueObjects\WatchSourceState;

final class WatchPlanStage
{
    public function __construct(
        private WatchStageContext $context,
        private WatchSourceRepositoryInterface $sources,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        [$watch, $run] = $this->context->entities($state);
        $run->start()->progress(WatchPipelineStage::PLAN);
        $urls = [];
        foreach ($this->sources->filterByWatch($watch) as $source) {
            if (!$this->isCollectableSource($source)) {
                continue;
            }
            $urls[] = [
                'url' => $this->sourceUrl($source),
                'reliability' => $source->getReliability(),
                'primary' => $source->isPrimary(),
                'discovered' => false,
                'title' => null,
            ];
        }
        $this->context->flushRuns();

        return $this->context->complete($state, WatchPipelineStage::PLAN, [
            'topic' => $watch->getTopic() ?? $watch->getName(),
            'mode' => $watch->getMode()->value,
            'tenant' => (string) $watch->getWorkspace()->getId(),
            'urls' => $urls,
        ]);
    }

    private function isCollectableSource(mixed $source): bool
    {
        return $source instanceof WatchSourceEntity
            && $source->getState() === WatchSourceState::ACTIVE
            && $source->getKind() !== WatchSourceKind::QUERY;
    }

    private function sourceUrl(WatchSourceEntity $source): string
    {
        $url = $source->getValue();
        if ($source->getKind() !== WatchSourceKind::DOMAIN) {
            return $url;
        }

        return str_contains($url, '://') ? $url : 'https://' . $url;
    }
}
