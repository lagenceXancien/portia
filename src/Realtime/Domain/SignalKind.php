<?php

declare(strict_types=1);

namespace Realtime\Domain;

/**
 * Everything a signal can say. It never says more: the subscriber reads what changed from the
 * application, with its own rights.
 */
enum SignalKind: string
{
    /** Work is waiting for the subscriber. */
    case Jobs = 'jobs';

    /** The rules that apply to the subscriber changed. */
    case Policy = 'policy';
}
