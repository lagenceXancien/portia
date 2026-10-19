<?php

declare(strict_types=1);

namespace Stat\Domain\Repositories;

use DateTimeImmutable;
use DateTimeInterface;
use Stat\Domain\ValueObjects\ProductEventName;
use Traversable;

interface ProductEventRepositoryInterface
{
    /**
     * Adds $count occurrences of an event to the daily aggregate. The values
     * are trusted here: sanitization happens at the API boundary.
     */
    public function track(
        ProductEventName $name,
        string $module,
        string $attribute,
        DateTimeImmutable $day,
        int $count = 1,
    ): void;

    /**
     * Daily aggregates between two dates (inclusive), summed per
     * (date, name, module, attribute).
     *
     * @return Traversable<array{date:string,name:string,module:string,attribute:string,count:int}>
     */
    public function findBetween(
        DateTimeInterface $start,
        DateTimeInterface $end,
    ): Traversable;
}
