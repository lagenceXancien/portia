<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Probe;

final class TemporalProbeResult
{
    public readonly bool $successful;

    public function __construct(
        public readonly string $nonce,
        public readonly int $attempt,
        public readonly string $workerTimestamp,
    ) {
        $this->successful = true;
    }
}
