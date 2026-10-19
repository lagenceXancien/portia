<?php

declare(strict_types=1);

namespace Watch\Application\Services;

final readonly class WatchSchedulerResult
{
    /** @param list<array{watch_id:string,code:string}> $errors */
    public function __construct(
        public int $examined,
        public int $started,
        public int $duplicates,
        public int $failed,
        public array $errors,
        public int $quotaBlocked = 0,
    ) {
    }
}
