<?php

declare(strict_types=1);

namespace Watch\Domain\Observability;

interface WatchTelemetryInterface
{
    /** @param array<string,string|int|float|bool|null> $attributes */
    public function trace(
        string $name,
        int $startedAtUnixNano,
        int $endedAtUnixNano,
        array $attributes = [],
        WatchTraceOutcome $outcome = WatchTraceOutcome::SUCCESS,
    ): void;
    /** @param array<string,string|int|float|bool|null> $attributes */
    public function counter(string $name, int|float $value = 1, array $attributes = []): void;
    /** @return array{otel:bool,langfuse:bool,content_capture:bool} */
    public function configuration(): array;
}
