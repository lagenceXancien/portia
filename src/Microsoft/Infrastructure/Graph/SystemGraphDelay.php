<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

final class SystemGraphDelay implements GraphDelayInterface
{
    public function waitMilliseconds(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }
}
