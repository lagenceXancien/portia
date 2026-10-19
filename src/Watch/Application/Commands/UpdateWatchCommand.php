<?php

declare(strict_types=1);

namespace Watch\Application\Commands;

use Watch\Domain\Entities\WatchEntity;

final readonly class UpdateWatchCommand
{
    public function __construct(
        public WatchEntity $watch,
        public UpdateWatchOptions $options = new UpdateWatchOptions(),
    ) {
    }
}
