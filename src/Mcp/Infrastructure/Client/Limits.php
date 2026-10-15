<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

use Shared\Infrastructure\Http\GuardedClientInterface;

/**
 * How much a single exchange may cost: bytes read, seconds of silence, and
 * seconds in total. Tool calls get more patience than listings, because a
 * tool may legitimately work for minutes -- rendering a video, say -- while
 * a listing that slow means something is wrong.
 */
final class Limits
{
    public function __construct(
        public readonly int $maxBytes,
        public readonly float $idleTimeout,
        public readonly float $maxDuration,
    ) {
    }

    /** Discovery, handshakes and listing tools. */
    public static function listing(): self
    {
        return new self(2 * 1024 * 1024, 30.0, 60.0);
    }

    /** Calling a tool. */
    public static function call(): self
    {
        return new self(1024 * 1024, 120.0, 300.0);
    }

    public function apply(GuardedClientInterface $client): GuardedClientInterface
    {
        return $client
            ->withMaxBytes($this->maxBytes)
            ->withIdleTimeout($this->idleTimeout)
            ->withMaxDuration($this->maxDuration);
    }
}
