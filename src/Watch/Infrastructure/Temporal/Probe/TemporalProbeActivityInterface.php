<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Probe;

use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;

#[ActivityInterface(prefix: 'Avatawork.Watch.Probe.')]
interface TemporalProbeActivityInterface
{
    #[ActivityMethod(name: 'Avatawork.Watch.Probe.Ping')]
    public function ping(TemporalProbeInput $input): TemporalProbeResult;
}
