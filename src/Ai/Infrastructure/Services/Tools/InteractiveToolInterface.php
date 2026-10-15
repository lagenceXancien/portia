<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;

/**
 * A tool whose call is resolved by the user, not by the server.
 *
 * The agent loop never invokes call() on these. When a model asks for one, the
 * loop yields the call and ends the turn, leaving a ToolPart in the `call`
 * state on the assistant message. The answer arrives later as a separate
 * request, which writes the result into that part and resumes generation from
 * it -- see GenerateMessageCommandHandler.
 *
 * Invariant relied upon by the resume path and by the UI: a message carries at
 * most one pending interactive tool part. The loop enforces it by suspending on
 * only the first interactive call in a batch and dropping the rest.
 */
interface InteractiveToolInterface extends ToolInterface
{
    /**
     * Turn what the client posted into the result the model will read.
     *
     * Each interactive tool asks for something of a different shape, and only
     * the tool that wrote the call knows what a well-formed answer to it looks
     * like. This is where a client's invention gets dropped: whatever comes
     * back must be checked against the call's own params, so a payload naming
     * something that was never asked cannot change what the model reads.
     *
     * @param array<string,mixed> $answers as posted
     * @return array<string,mixed> as the model reads it
     */
    public function normalizeAnswer(
        ConversationEntity $conversation,
        ToolPart $call,
        array $answers,
    ): array;
}
