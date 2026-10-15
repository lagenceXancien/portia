<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

/**
 * What came back from one exchange: the HTTP status, its headers, and the
 * JSON-RPC message answering the request, when there was one.
 *
 * The status matters beyond the message: era detection, sessions and
 * sign-in all hinge on it.
 */
final class Reply
{
    /**
     * @param array<string,string> $headers Lowercased names.
     * @param array<string,mixed>|null $message
     */
    public function __construct(
        public readonly int $status,
        private readonly array $headers,
        public readonly ?array $message,
    ) {
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function isSuccess(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
