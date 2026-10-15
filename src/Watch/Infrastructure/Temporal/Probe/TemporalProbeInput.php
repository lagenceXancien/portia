<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Probe;

use InvalidArgumentException;

final class TemporalProbeInput
{
    public function __construct(
        public readonly string $nonce,
        public readonly int $timerSeconds = 1,
        public readonly int $failureCount = 0,
    ) {
        if (trim($this->nonce) === '') {
            throw new InvalidArgumentException('Temporal probe nonce cannot be empty.');
        }

        if ($this->timerSeconds < 0 || $this->timerSeconds > 30) {
            throw new InvalidArgumentException('Temporal probe timer must be between 0 and 30 seconds.');
        }

        if ($this->failureCount < 0 || $this->failureCount > 2) {
            throw new InvalidArgumentException('Temporal probe can request at most two failures.');
        }
    }
}
