<?php

declare(strict_types=1);

namespace Realtime\Application;

use Realtime\Domain\Channel;
use Realtime\Domain\Identifier;

/** What an authenticator lets in: who it is, and the only channels it will hear. */
final class Grant
{
    public readonly string $identifier;

    /** @var list<Channel> */
    public readonly array $channels;

    public function __construct(string $identifier, Channel ...$channels)
    {
        $this->identifier = (new Identifier($identifier))->value;
        $this->channels = array_values($channels);
    }
}
