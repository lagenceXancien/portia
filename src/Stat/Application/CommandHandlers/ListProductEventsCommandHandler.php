<?php

declare(strict_types=1);

namespace Stat\Application\CommandHandlers;

use Stat\Application\Commands\ListProductEventsCommand;
use Stat\Domain\Repositories\ProductEventRepositoryInterface;
use Traversable;

class ListProductEventsCommandHandler
{
    public function __construct(
        private ProductEventRepositoryInterface $repo,
    ) {
    }

    /**
     * @return Traversable<array{date:string,name:string,module:string,attribute:string,count:int}>
     */
    public function handle(ListProductEventsCommand $cmd): Traversable
    {
        return $this->repo->findBetween($cmd->startDate, $cmd->endDate);
    }
}
