<?php

declare(strict_types=1);

namespace Realtime\Domain;

/** Where a signal is sent: one thing of one family, for example one computer. */
final class Channel
{
    public readonly string $identifier;

    public function __construct(public readonly ChannelNamespace $namespace, string $identifier)
    {
        $this->identifier = (new Identifier($identifier))->value;
    }

    public function name(): string
    {
        return $this->namespace->value . ':' . $this->identifier;
    }
}
