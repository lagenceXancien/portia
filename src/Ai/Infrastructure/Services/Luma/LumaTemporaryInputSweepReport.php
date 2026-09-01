<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Luma;

final readonly class LumaTemporaryInputSweepReport
{
    public function __construct(
        public bool $executed,
        public int $scanned,
        public int $candidates,
        public int $deleted,
        public int $failed,
        public bool $remaining,
    ) {
    }

    public function isSuccessful(): bool
    {
        return $this->executed && $this->failed === 0 && !$this->remaining;
    }
}
