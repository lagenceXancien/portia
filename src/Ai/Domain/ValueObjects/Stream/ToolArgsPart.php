<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Override;

/**
 * The arguments of a tool call that is still being written, as far as they can
 * be read.
 *
 * `tool-start` says a call has begun and `tool-call` says what it was, with
 * nothing in between — which for Canvas is the whole time the document is
 * being written. The UI needs a little of what is coming before then: what
 * kind of document this is decides whether the reader gets it in the thread or
 * as a chip that opens the panel, and a placeholder that guesses wrong stands
 * in the wrong shape for the entire write and then jumps.
 *
 * Carries only the short leading properties that have arrived whole, never the
 * payload behind them — see PartialArguments. Transient and advisory, like
 * `tool-start`: it is never persisted as a MessagePart, may be emitted any
 * number of times or not at all, and the `tool-call` that follows carries every
 * argument in full regardless.
 */
final class ToolArgsPart extends AbstractStreamPart
{
    /**
     * @param array<string, string|int|float|bool|null> $params
     * @param bool $final whether this is the last of the arguments that can be
     *                    read ahead of the call — everything after it is the
     *                    payload, so a reader waiting on a property it has not
     *                    seen should stop waiting
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $params = [],
        public readonly bool $final = false,
    ) {}

    #[Override]
    public function getType(): string
    {
        return 'tool-args';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'params' => $this->params,
            'final' => $this->final,
        ];
    }
}
