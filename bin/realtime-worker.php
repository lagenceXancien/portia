#!/usr/bin/env php
<?php

declare(strict_types=1);

use Realtime\Infrastructure\Centrifugo\ProxyWorker;
use RoadRunner\Centrifugo\CentrifugoWorker;
use RoadRunner\Centrifugo\Request\RequestFactory;
use Spiral\RoadRunner\Worker;

// Started by RoadRunner (deploy/realtime/roadrunner.yaml), never by hand: it
// answers Centrifugo, which asks who may open a connection and who may keep it.
// The standard output is the link with RoadRunner: nothing else may write to it.
ini_set('display_errors', 'stderr');

$container = require dirname(__DIR__) . '/bootstrap/app.php';

$worker = Worker::create();
$container->get(ProxyWorker::class)->serve(new CentrifugoWorker($worker, new RequestFactory($worker)));
