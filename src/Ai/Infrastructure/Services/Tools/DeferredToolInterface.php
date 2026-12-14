<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * An interactive tool whose answer comes from work done elsewhere, not from the user: the turn parks on the call
 * like on a question, the work starts once the parked message is saved, and the turn resumes on its result.
 *
 * The work never starts from the agent loop. GenerateMessageCommandHandler saves the parked message and the
 * conversation's AWAITING_INPUT state first, then calls start(), so whatever does the work can never answer a turn
 * that is not yet stored. The resume is a request like an answer to a question (POST with parent_id and answers),
 * and answer() reads the result from where the work left it: what the client posts is not the result. The one thing
 * a client can say is `declined` (the dismiss route): the person stopped waiting. QuestionAnswerResolver calls
 * answer(), never normalizeAnswer(), so the tool knows which message the call belongs to (a provider may reuse a
 * call id such as « call_0 » in two branches of one conversation).
 *
 * When the conversation moves on without the call (a new turn under the parked message, or its answer generated
 * again), release() gives the call its result and stops the work if it has not begun.
 */
interface DeferredToolInterface extends InteractiveToolInterface
{
    /**
     * The parked call's result, read from where its work stands.
     *
     * @param array<string,mixed> $answers what the client posted: only `declined` counts
     * @return array<string,mixed>
     * @throws \InvalidArgumentException while the work is not done and the client did not stop waiting
     */
    public function answer(MessageEntity $parked, ToolPart $call, array $answers): array;

    /**
     * The parked call's result when the conversation moved on without it; its work is stopped if it has not begun.
     * `may_have_run: true` in it says the work had begun, or ended, before it could be stopped: that result then
     * replaces a dismiss's « not done » stored meanwhile (QuestionAnswerResolver::startDeferred()).
     *
     * @return array<string,mixed>
     */
    public function release(MessageEntity $parked, ToolPart $call): array;

    /**
     * Start the work for this parked call.
     *
     * @return null|array<string,mixed> null when the work went out and the turn waits for it; the call's result now
     *   when it could not go out (nowhere to do it, bad parameters): the turn then ends on it, it never hangs
     */
    public function start(MessageEntity $parked, ToolPart $call, WorkspaceEntity $workspace, UserEntity $user): ?array;
}
