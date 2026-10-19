<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\VideoEntity;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use stdClass;

class VideoWebhookProcessor
{
    public function __construct(
        private OpenAiVideoDetailsReader $detailsReader,
        private OpenAiVideoAssetStore $assets,
        private CostCalculator $calculator,
        private BillingService $billing,
    ) {
    }

    public function __invoke(VideoEntity $video, stdClass $payload): void
    {
        $event = $this->detailsReader->read($payload);
        $cost = $this->applyProviderResult($video, $event);
        if ($event->state->isSuccess()) {
            // A fresh result is unread until someone opens it.
            $video->markCompleted();
        } else {
            $video->setState($event->state);
        }
        $this->settleBilling($video, $cost);
    }

    private function applyProviderResult(
        VideoEntity $video,
        OpenAiVideoDetails $event,
    ): ?CreditCount {
        if ($event->state->isSuccess()) {
            return $this->complete($video, $event);
        }

        $this->recordFailure($video, $event->details);
        return null;
    }

    private function complete(
        VideoEntity $video,
        OpenAiVideoDetails $event,
    ): CreditCount {
        $this->assets->attach($video, $event->externalId);
        $cost = $this->calculator->calculate(
            $this->duration($event->details),
            $video->getModel(),
            $this->quality($event->details),
            (array) $video->getRequestParams(),
        );
        $video->addCost($cost);

        return $cost;
    }

    private function quality(stdClass $details): int
    {
        $size = $details->size ?? null;
        if (
            is_string($size)
            && in_array($size, ['720x1280', '1280x720'], true)
        ) {
            return CostCalculator::QUALITY_SD;
        }
        if (
            is_string($size)
            && in_array($size, ['1024x1792', '1792x1024'], true)
        ) {
            return CostCalculator::QUALITY_HD;
        }

        return 0;
    }

    private function duration(stdClass $details): int
    {
        $seconds = $details->seconds ?? 4;
        $seconds = is_numeric($seconds) ? (int) $seconds : 4;

        return max(1, min(60, $seconds));
    }

    private function recordFailure(VideoEntity $video, stdClass $details): void
    {
        $reason = 'Unknown error';
        $providerError = $details->error ?? null;
        if ($providerError instanceof stdClass) {
            $candidate = $providerError->message
                ?? $providerError->code
                ?? $reason;
            $reason = is_scalar($candidate) ? (string) $candidate : $reason;
        }

        $video->addMeta('failure_reason', substr($reason, 0, 1000));
    }

    private function settleBilling(
        VideoEntity $video,
        ?CreditCount $cost,
    ): void {
        $reserved = new CreditCount(
            (float) ($video->getMeta('reserved_credit') ?: 0),
        );
        $this->billing->release(
            $video->getWorkspace(),
            $reserved,
            $video->getModel(),
        );

        if (!$cost instanceof CreditCount) {
            return;
        }

        $this->billing->consume(
            $video->getWorkspace(),
            $cost,
            $video->getModel(),
        );
    }
}
