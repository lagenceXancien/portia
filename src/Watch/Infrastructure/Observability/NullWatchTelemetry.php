<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Observability;

use Watch\Domain\Observability\WatchTelemetryInterface;
use Watch\Domain\Observability\WatchTraceOutcome;

final class NullWatchTelemetry implements WatchTelemetryInterface
{
    /** @inheritdoc */
    public function trace(
        string $name,
        int $startedAtUnixNano,
        int $endedAtUnixNano,
        array $attributes = [],
        WatchTraceOutcome $outcome = WatchTraceOutcome::SUCCESS,
    ): void {
    }

    /** @inheritdoc */
    public function counter(string $name, int|float $value = 1, array $attributes = []): void
    {
    }
    public function configuration(): array
    {
        return ['otel' => false, 'langfuse' => false, 'content_capture' => false];
    }
}
