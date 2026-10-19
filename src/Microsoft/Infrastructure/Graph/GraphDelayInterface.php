<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

interface GraphDelayInterface
{
    public function waitMilliseconds(int $milliseconds): void;
}
