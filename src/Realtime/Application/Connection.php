<?php

declare(strict_types=1);

namespace Realtime\Application;

use Realtime\Domain\Channel;
use Realtime\Domain\Subject;

/** A connection the application accepted. */
final class Connection
{
    /** @param list<Channel> $channels */
    public function __construct(
        public readonly Subject $subject,
        public readonly array $channels,
        public readonly int $expiresAt,
    ) {
    }

    /** @return list<string> */
    public function channelNames(): array
    {
        return array_map(static fn (Channel $channel): string => $channel->name(), $this->channels);
    }
}
