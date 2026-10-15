#!/usr/bin/env php
<?php
declare(strict_types=1);
use AgentWork\Infrastructure\RuntimeProfile;
use AgentWork\Infrastructure\Temporal\MissionActivity;
use AgentWork\Infrastructure\Temporal\MissionWorkflow;
use Temporal\WorkerFactory;
use Temporal\Worker\WorkerOptions;
ini_set('display_errors', 'stderr');
$container = require dirname(__DIR__) . '/bootstrap/app.php';
$profile = $container->get(RuntimeProfile::class);
$concurrency = (int) $profile->get('worker_concurrency', 0);
if ($concurrency < 1) { throw new RuntimeException('Set worker_concurrency in AGENT_WORK_PROFILE.'); }
$factory = WorkerFactory::create();
$worker = $factory->newWorker((string) env('AGENT_WORK_TASK_QUEUE', 'avatawork-missions-v1'),
    WorkerOptions::new()->withMaxConcurrentActivityExecutionSize($concurrency));
$worker->registerWorkflowTypes(MissionWorkflow::class);
$worker->registerActivityImplementations($container->get(MissionActivity::class));
$factory->run();
