<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Probe;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Temporal\Activity;
use Throwable;

final class TemporalProbeActivity implements TemporalProbeActivityInterface
{
    public function ping(TemporalProbeInput $input): TemporalProbeResult
    {
        $attempt = 1;
        try {
            $attempt = max(1, Activity::getInfo()->attempt);
        } catch (Throwable) {
            // A direct call is useful for the local contract test. Temporal
            // supplies the authoritative attempt number inside a worker.
        }

        if ($attempt <= $input->failureCount) {
            throw new RuntimeException('Requested Temporal probe retry.');
        }

        return new TemporalProbeResult(
            $input->nonce,
            $attempt,
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
        );
    }
}
