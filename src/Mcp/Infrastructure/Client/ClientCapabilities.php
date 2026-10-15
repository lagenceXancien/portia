<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

/**
 * What this client tells servers it supports.
 *
 * Only the MCP Apps extension: tools may come with an interface, which the
 * chat shows. Nothing else -- no sampling, elicitation or roots -- so a server
 * cannot pause a call to ask this client for input it has no way to give.
 *
 * Declared whether or not an admin has switched interfaces off: tool lists
 * are cached, and a server may list different tools to a client that
 * supports interfaces. Switched off, the chat simply falls back to text.
 */
final class ClientCapabilities
{
    public const UI_EXTENSION = 'io.modelcontextprotocol/ui';
    public const UI_MIME_TYPE = 'text/html;profile=mcp-app';

    /**
     * @return array<string,mixed>
     */
    public static function declared(): array
    {
        return [
            'extensions' => [
                self::UI_EXTENSION => ['mimeTypes' => [self::UI_MIME_TYPE]],
            ],
        ];
    }
}
