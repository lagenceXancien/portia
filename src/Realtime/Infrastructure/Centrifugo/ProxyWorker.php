<?php

declare(strict_types=1);

namespace Realtime\Infrastructure\Centrifugo;

use RoadRunner\Centrifugo\CentrifugoWorkerInterface;

/** The life of a realtime worker: one question of the event server after another, until it must leave. */
final class ProxyWorker
{
    public function __construct(private ProxyRequestHandler $handler)
    {
    }

    public function serve(CentrifugoWorkerInterface $centrifugo): void
    {
        while ($request = $centrifugo->waitRequest()) {
            if (!$this->handler->handle($request, time())) {
                // RoadRunner replaces a worker that leaves.
                return;
            }
        }
    }
}
