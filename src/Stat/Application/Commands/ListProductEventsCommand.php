<?php

declare(strict_types=1);

namespace Stat\Application\Commands;

use DateTimeInterface;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use Stat\Application\CommandHandlers\ListProductEventsCommandHandler;

#[Handler(ListProductEventsCommandHandler::class)]
class ListProductEventsCommand
{
    public function __construct(
        public DateTimeInterface $startDate,
        public DateTimeInterface $endDate,
    ) {
    }
}
