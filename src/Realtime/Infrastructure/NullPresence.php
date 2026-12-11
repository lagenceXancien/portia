<?php

declare(strict_types=1);

namespace Realtime\Infrastructure;

use Override;
use Realtime\Application\PresenceInterface;
use Realtime\Domain\Channel;

/**
 * The presence of an installation without an event server: nobody is connected.
 *
 * @SuppressWarnings(PHPMD.UnusedFormalParameter) the answer is the same for every channel
 */
final class NullPresence implements PresenceInterface
{
    #[Override]
    public function isPresent(Channel $channel): bool
    {
        return false;
    }
}
