#!/usr/bin/env php
<?php

declare(strict_types=1);

use Temporal\Activity;
use Temporal\WorkerFactory;
use Watch\Infrastructure\Temporal\WatchTemporalWorker;
use Watch\Infrastructure\Temporal\Execute\DeterministicWatchStageExecutor;
use Watch\Infrastructure\Temporal\Execute\ExecuteWatchActivity;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStageExecutorInterface;
use Watch\Domain\Observability\WatchTelemetryInterface;
use Watch\Application\Services\WatchWorkerHeartbeatService;

ini_set('display_errors', 'stderr');

$root = dirname(__DIR__);
$testMode = getenv('WATCH_TEMPORAL_TEST_MODE') === '1';
if ($testMode) {
    require $root . '/bootstrap/autoload.php';
    $executor = new DeterministicWatchStageExecutor(
        delayMilliseconds: max(0, (int) getenv('WATCH_TEMPORAL_TEST_DELAY_MS')),
    );
    $telemetry = null;
    $heartbeat = null;
} else {
    /** @var \Psr\Container\ContainerInterface $container */
    $container = require $root . '/bootstrap/app.php';
    /** @var WatchPipelineStageExecutorInterface $executor */
    $executor = $container->get(WatchPipelineStageExecutorInterface::class);
    /** @var WatchTelemetryInterface $telemetry */
    $telemetry = $container->get(WatchTelemetryInterface::class);
    /** @var WatchWorkerHeartbeatService $heartbeat */
    $heartbeat = $container->get(WatchWorkerHeartbeatService::class);
}

$taskQueue = env('TEMPORAL_TASK_QUEUE', false);
$activity = new ExecuteWatchActivity(
    $executor,
    $telemetry,
    $heartbeat,
    static function (array $details): void {
        Activity::heartbeat($details);
    },
);
$worker = new WatchTemporalWorker(
    $activity,
    $heartbeat,
    WorkerFactory::create(),
);

exit($worker->run(is_string($taskQueue) ? $taskQueue : null));
