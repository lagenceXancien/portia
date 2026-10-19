<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

use InvalidArgumentException;

final readonly class WatchSourceProfile
{
    public function __construct(
        public float $reliability = 0.5,
        public WatchSourceAuthority $authority = WatchSourceAuthority::STANDARD,
    ) {
        if ($this->reliability < 0.0 || $this->reliability > 1.0) {
            throw new InvalidArgumentException('Source reliability must be between zero and one.');
        }
    }

    public function isPrimary(): bool
    {
        return $this->authority === WatchSourceAuthority::PRIMARY;
    }
}
