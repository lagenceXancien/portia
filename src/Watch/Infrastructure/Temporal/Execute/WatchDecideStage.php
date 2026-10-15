<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Application\Services\WatchAlertManager;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;
use Watch\Domain\ValueObjects\WatchSignalDisposition;

final class WatchDecideStage
{
    public function __construct(
        private WatchStageContext $context,
        private WatchSignalRepositoryInterface $signals,
        private WatchAlertManager $alertManager,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        [, $run] = $this->context->entities($state);
        $created = 0;
        foreach ($this->signals->filterByRun($run) as $signal) {
            if (!$this->isImmediate($signal)) {
                continue;
            }
            if ($this->alertManager->createForSignal($signal) !== null) {
                ++$created;
            }
        }

        return $this->context->complete(
            $state,
            WatchPipelineStage::DECIDE,
            [],
            ['alerts_created' => $created],
        );
    }

    private function isImmediate(mixed $signal): bool
    {
        return $signal instanceof WatchSignalEntity
            && $signal->getDisposition() === WatchSignalDisposition::IMMEDIATE;
    }
}
