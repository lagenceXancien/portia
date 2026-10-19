<?php

declare(strict_types=1);

namespace WorkFolder\Application\Queries;

/** @template T */
final readonly class OverviewCollection
{
    /**
     * @param list<T> $data
     */
    public function __construct(
        public array $data,
        public bool $hasMore,
        public ?string $nextCursor,
    ) {
    }
}
