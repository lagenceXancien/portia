<?php

declare(strict_types=1);

namespace Composio\Domain\Events;

use Composio\Infrastructure\Listeners\CheckRefusedConnection;
use Easy\EventDispatcher\Attributes\Listener;

/** An action was refused because its account no longer opens (29/12). */
#[Listener(CheckRefusedConnection::class)]
final class ConnectionRefusedEvent
{
    public function __construct(
        public readonly string $userId,
        public readonly string $accountId,
    ) {
    }
}
