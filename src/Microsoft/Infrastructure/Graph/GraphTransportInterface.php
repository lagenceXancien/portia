<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

interface GraphTransportInterface
{
    public function send(GraphTransportRequest $request): GraphTransportResponse;
}
