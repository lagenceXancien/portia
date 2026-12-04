#!/usr/bin/env php
<?php

declare(strict_types=1);

use Realtime\Infrastructure\Centrifugo\ProxyRequestHandler;
use RoadRunner\Centrifugo\CentrifugoWorker;
use RoadRunner\Centrifugo\Request\RequestFactory;
use Spiral\RoadRunner\Worker;

// Started by RoadRunner (deploy/realtime/roadrunner.yaml), never by hand: it
// answers Centrifugo, which asks who may open a connection and who may keep it.
// The standard output is the link with RoadRunner: nothing else may write to it.
ini_set('display_errors', 'stderr');

$container = require dirname(__DIR__) . '/bootstrap/app.php';

/** @var ProxyRequestHandler $handler */
$handler = $container->get(ProxyRequestHandler::class);

$worker = Worker::create();
$centrifugo = new CentrifugoWorker($worker, new RequestFactory($worker));

while ($request = $centrifugo->waitRequest()) {
    if (!$handler->handle($request, time())) {
        // RoadRunner replaces a worker that leaves.
        break;
    }
}
