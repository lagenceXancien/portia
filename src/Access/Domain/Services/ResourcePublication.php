<?php

declare(strict_types=1);

namespace Access\Domain\Services;

use DateTimeInterface;

/**
 * A resource's public link.
 *
 * Carries the expiry rather than a bare on/off flag: a client presentation's
 * link can be given a deadline, and a contract that only knew "shared / not
 * shared" would quietly drop it the first time anything round-tripped through
 * this layer.
 */
final readonly class ResourcePublication
{
    public function __construct(
        public bool $enabled,
        public ?string $path = null,
        public ?DateTimeInterface $expiresAt = null,
    ) {
    }

    public static function none(): self
    {
        return new self(false);
    }
}
