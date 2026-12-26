<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

final class ParkedCalls
{
    /** What the model reads for the calls it made once its steps were spent: they used to vanish (25/12). */
    public const NO_STEP_LEFT = 'Not run: this answer has used all its steps. Answer from what you already have and '
        . 'say plainly what is left undone, or use one of the tools you still have to hand the rest over or to ask.';

    /** @param array<string,mixed> $answers */
    public static function declined(array $answers): string
    {
        $why = is_string($answers['reason'] ?? null) ? trim(mb_substr($answers['reason'], 0, 500)) : '';

        return 'The person declined this call, so it was not made. ' . ($why === ''
            ? 'Do not try it again; continue without it, or ask them what they would like instead.'
            : 'Their reason: "' . $why . '". Take it into account: correct the call and ask again if that is what '
                . 'they want, or go on without it.');
    }

    /**
     * The calls a turn stops on. Every action waiting for a yes or a no is asked at once, so that the person answers
     * them together; a question stops alone.
     *
     * @param non-empty-list<array{id:string,name:string,params:array<mixed>}> $interactive
     * @return non-empty-list<array{id:string,name:string,params:array<mixed>}>
     */
    public static function of(array $interactive, ToolCollection $tools): array
    {
        $isApproval = static fn (array $call): bool => $tools->find($call['name']) instanceof ApprovalToolInterface;

        if (!$isApproval($interactive[0])) {
            return [$interactive[0]];
        }
        $others = array_filter(array_slice($interactive, 1), $isApproval);

        return [$interactive[0], ...array_slice(array_values($others), 0, ToolCollection::MAX_CALLS_PER_TURN - 1)];
    }
}
