<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Application\Services\WatchNotificationService;
use Watch\Domain\ValueObjects\WatchRunStatus;

final class WatchDeliverStage
{
    public function __construct(
        private WatchStageContext $context,
        private WatchNotificationService $notifications,
    ) {
    }

    public function execute(WatchStageState $state): WatchStageState
    {
        [$watch, $run] = $this->context->entities($state);
        foreach ($state->errors as $error) {
            $run->addError(
                $error['code'],
                'A watch step partly failed.',
                $error['retryable'],
            );
        }
        $status = $state->errors === []
            ? WatchRunStatus::SUCCEEDED
            : WatchRunStatus::PARTIAL;
        $run->progress(WatchPipelineStage::DELIVER)
            ->complete($status, $state->usage);
        $state->errors === [] ? $watch->recordSuccess() : $watch->recordPartial();
        $this->context->flushRuns();
        $delivery = $this->notifications->deliverRunAlerts($run);

        return $this->context->complete(
            $state,
            WatchPipelineStage::DELIVER,
            [],
            [
                'delivered' => $delivery['delivered'],
                'delivery_failed' => $delivery['failed'],
                'delivery_skipped' => $delivery['skipped'],
            ],
        );
    }
}
