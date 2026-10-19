<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

final class WatchPipelineStage
{
    public const PLAN = 'planning';
    public const DISCOVER = 'discovery';
    public const COLLECT = 'collection';
    public const NORMALIZE = 'normalization';
    public const DEDUPLICATE = 'deduplication';
    public const ANALYZE = 'analysis';
    public const CORROBORATE = 'corroboration';
    public const PERSIST = 'persistence';
    public const DECIDE = 'alert_decision';
    public const DELIVER = 'delivery';
    public const CANCEL = 'cancellation';
    public const FAIL = 'failure';

    public const ORDER = [
        self::PLAN,
        self::DISCOVER,
        self::COLLECT,
        self::NORMALIZE,
        self::DEDUPLICATE,
        self::ANALYZE,
        self::CORROBORATE,
        self::PERSIST,
        self::DECIDE,
        self::DELIVER,
    ];

    private function __construct()
    {
    }
}
