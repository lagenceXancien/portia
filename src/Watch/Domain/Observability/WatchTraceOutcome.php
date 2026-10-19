<?php

declare(strict_types=1);

namespace Watch\Domain\Observability;

enum WatchTraceOutcome
{
    case SUCCESS;
    case FAILURE;
}
