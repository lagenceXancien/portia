<?php

declare(strict_types=1);

namespace Tests\Support;

use Realtime\Application\PresenceInterface;
use Realtime\Domain\Channel;

/** An event server where the channels listed in $present are heard; every question is written down. */
final class FakePresence implements PresenceInterface
{
    /** @var list<string> channel names */
    public array $present = [];

    /** @var list<string> channel names, in the order asked */
    public array $asked = [];

    public function isPresent(Channel $channel): bool
    {
        $this->asked[] = $channel->name();

        return in_array($channel->name(), $this->present, true);
    }
}
