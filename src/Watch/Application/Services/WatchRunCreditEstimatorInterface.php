<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use Watch\Domain\Entities\WatchEntity;

interface WatchRunCreditEstimatorInterface
{
    public function estimateMaximumCredits(WatchEntity $watch): float;
}
