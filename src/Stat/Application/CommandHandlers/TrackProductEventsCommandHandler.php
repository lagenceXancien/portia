<?php

declare(strict_types=1);

namespace Stat\Application\CommandHandlers;

use DateTimeImmutable;
use Stat\Application\Commands\TrackProductEventsCommand;
use Stat\Domain\Repositories\ProductEventRepositoryInterface;

class TrackProductEventsCommandHandler
{
    public function __construct(
        private ProductEventRepositoryInterface $repo,
    ) {
    }

    /** @return int the number of occurrences recorded */
    public function handle(TrackProductEventsCommand $cmd): int
    {
        // Collapse the batch before touching the repository: within one
        // request, a second track() for the same key would not see the entity
        // persisted by the first one (it is not flushed yet) and would insert
        // a needless duplicate row.
        $aggregated = [];

        foreach ($cmd->events as $event) {
            $key = $event['name']->value . '|' . $event['module'] . '|' . $event['attribute'];

            if (!isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'name' => $event['name'],
                    'module' => $event['module'],
                    'attribute' => $event['attribute'],
                    'count' => 0,
                ];
            }

            $aggregated[$key]['count']++;
        }

        $day = new DateTimeImmutable('today');
        $recorded = 0;

        foreach ($aggregated as $event) {
            $this->repo->track(
                $event['name'],
                $event['module'],
                $event['attribute'],
                $day,
                $event['count'],
            );

            $recorded += $event['count'];
        }

        return $recorded;
    }
}
