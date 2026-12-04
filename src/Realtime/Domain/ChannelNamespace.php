<?php

declare(strict_types=1);

namespace Realtime\Domain;

/**
 * Every family of channels of the event server, one per usage. The server knows the same list
 * (deploy/realtime/centrifugo.json): a channel outside it is refused there.
 */
enum ChannelNamespace: string
{
    /** One computer running Portia Desktop. */
    case Device = 'device';

    /** One person, on every screen they have open. */
    case User = 'user';

    /** One conversation of the Chat. */
    case Conversation = 'conversation';

    /** One mission of an Agent. */
    case Mission = 'mission';
}
