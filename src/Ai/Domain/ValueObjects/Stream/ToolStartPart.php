<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

/**
 * A tool call has begun, but its arguments are still streaming.
 *
 * Providers only surface a complete `tool-call` once the model has finished
 * writing every argument. For a tool whose argument *is* the payload — Canvas
 * writes a whole document into one — that can be a long, silent gap with
 * nothing on screen. This part fires as soon as the provider names the tool,
 * so the UI can show what is coming.
 *
 * Transient and advisory: it carries no arguments, is never persisted as a
 * MessagePart, and a provider that cannot detect the start simply never emits
 * it — the `tool-call` that follows is unchanged either way.
 */
final class ToolStartPart extends AbstractStreamPart
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    #[Override]
    public function getType(): string
    {
        return 'tool-start';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
        ];
    }
}
