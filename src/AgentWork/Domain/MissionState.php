<?php

declare(strict_types=1);

namespace AgentWork\Domain;

enum MissionState: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case WAITING_USER = 'waiting_user';
    case WAITING_APPROVAL = 'waiting_approval';
    case WAITING_BUDGET = 'waiting_budget';
    case PAUSED = 'paused';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
    case RECONCILIATION = 'reconciliation';

    public function terminal(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::FAILED, self::CANCELLED], true);
    }
}
