<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\Graph;

interface GraphJitterInterface
{
    public function milliseconds(int $maximum): int;
}
