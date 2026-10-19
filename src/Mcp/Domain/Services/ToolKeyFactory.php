<?php

declare(strict_types=1);

namespace Mcp\Domain\Services;

use Mcp\Domain\ValueObjects\Handle;
use Mcp\Domain\ValueObjects\ToolKey;
use Mcp\Domain\ValueObjects\ToolName;

/**
 * Names a connector tool the way the model will see it: mcp_{handle}_{slug}.
 *
 * Several constraints at once. Every LLM provider limits function names to
 * ^[a-zA-Z0-9_-]{1,64}$, while an MCP tool name may run to 128 characters
 * and contain dots. The key is stored with every tool call in the chat
 * history and must resolve from the key alone, and two servers -- or two
 * users' connections to one server -- may each have a "search". The
 * connection's handle makes the key unique; the slug keeps it readable.
 *
 * Minted once per tool and stored, so a key never changes while the tool
 * exists, even if the server renames nothing but its description.
 */
final class ToolKeyFactory
{
    /**
     * @param array<string,true> $taken Keys already used by this connection.
     */
    public function create(Handle $handle, ToolName $name, array $taken = []): ToolKey
    {
        $prefix = ToolKey::PREFIX . $handle->value . '_';
        $room = ToolKey::MAX_LENGTH - strlen($prefix);

        $slug = strtolower($name->value);
        $slug = preg_replace('/[^a-z0-9]+/', '_', $slug) ?? '';
        $slug = trim($slug, '_');
        $slug = $slug === '' ? 'tool' : $slug;

        $key = $prefix . rtrim(substr($slug, 0, $room), '_');

        // Two names can reduce to one slug ("get.user" and "get_user").
        for ($n = 2; isset($taken[$key]); $n++) {
            $suffix = '_' . $n;
            $key = $prefix . rtrim(substr($slug, 0, $room - strlen($suffix)), '_') . $suffix;
        }

        return new ToolKey($key);
    }
}
