#!/usr/bin/env php
<?php

declare(strict_types=1);

use Microsoft\Infrastructure\Temporal\SharePointImportActivity;
use Microsoft\Infrastructure\Temporal\SharePointTemporalWorker;
use Temporal\WorkerFactory;

$container = require dirname(__DIR__) . '/bootstrap/app.php';
$activity = $container->get(SharePointImportActivity::class);
$worker = new SharePointTemporalWorker($activity, WorkerFactory::create());
exit($worker->run(env('TEMPORAL_SHAREPOINT_TASK_QUEUE') ?: null));
