<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Bindings;

use Application;

interface WatchBindingRegistrarInterface
{
    public function register(Application $app): void;
}
