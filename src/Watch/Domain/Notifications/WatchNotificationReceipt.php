<?php

declare(strict_types=1);

namespace Watch\Domain\Notifications;

final readonly class WatchNotificationReceipt
{
    public function __construct(public string $reference)
    {
    }
}
