<?php

declare(strict_types=1);

namespace Stat\Application\Commands;

use Shared\Infrastructure\CommandBus\Attributes\Handler;
use Stat\Application\CommandHandlers\TrackProductEventsCommandHandler;

#[Handler(TrackProductEventsCommandHandler::class)]
class TrackProductEventsCommand
{
    /**
     * Already sanitized at the API boundary.
     *
     * @param list<array{name:\Stat\Domain\ValueObjects\ProductEventName,module:string,attribute:string}> $events
     */
    public function __construct(
        public array $events = [],
    ) {
    }
}
