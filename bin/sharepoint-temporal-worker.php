#!/usr/bin/env php
<?php

declare(strict_types=1);

use Microsoft\Infrastructure\Temporal\SharePointImportActivity;
use Microsoft\Infrastructure\Temporal\SharePointTemporalWorker;
use Temporal\WorkerFactory;

$service = require dirname(__DIR__) . '/bootstrap/worker.php';
$activity = static fn (): SharePointImportActivity => $service(SharePointImportActivity::class);
$activity();
$worker = new SharePointTemporalWorker($activity, WorkerFactory::create());
exit($worker->run(env('TEMPORAL_SHAREPOINT_TASK_QUEUE') ?: null));
