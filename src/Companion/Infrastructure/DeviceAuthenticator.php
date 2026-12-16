<?php

declare(strict_types=1);

namespace Companion\Infrastructure;

use Easy\Container\Attributes\Inject;
use Override;
use Realtime\Application\ConnectionAttempt;
use Realtime\Application\ConnectionAuthenticatorInterface;
use Realtime\Application\Grant;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;

/**
 * Lets a linked computer listen on the event server with its own token, on its own channel only: the
 * Chat and « My computers » ring it there when an action waits for it. Registered under « device ».
 *
 * A token that is malformed, unknown, unlinked, or whose owner is no longer active is a "no". A database
 * that cannot answer lets its exception through: the event server is told to retry later.
 *
 * With the event server turned off in Portia, every computer is a "no": nothing would ring it there, so it is
 * refused, asks Portia again, and goes back to asking for work on its own.
 */
final class DeviceAuthenticator implements ConnectionAuthenticatorInterface
{
    public function __construct(
        private CompanionStore $store,
        #[Inject('config.realtime.enabled')]
        private bool $enabled,
    ) {
    }

    #[Override]
    public function authenticate(ConnectionAttempt $attempt): ?Grant
    {
        $token = $attempt->bearerToken();
        // Every token a computer receives has this shape: anything else is not one, and costs no query.
        if (!$this->enabled || $token === null || preg_match('/\Apc_[0-9a-f]{64}\z/', $token) !== 1) {
            return null;
        }

        $device = $this->store->linkedDeviceId($token);

        return $device === null ? null : new Grant($device, new Channel(ChannelNamespace::Device, $device));
    }

    #[Override]
    public function mayContinue(string $identifier): bool
    {
        return $this->enabled && $this->store->isLinked($identifier);
    }
}
