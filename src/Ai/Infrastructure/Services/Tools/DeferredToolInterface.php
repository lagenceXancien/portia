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
 * and normalizeAnswer() reads the result from where the work left it: what the client posts is not the result.
 * The one thing a client can say is `declined` (the dismiss route): the person stopped waiting.
 */
interface DeferredToolInterface extends InteractiveToolInterface
{
    /**
     * Start the work for this parked call.
     *
     * @return null|array<string,mixed> null when the work went out and the turn waits for it; the call's result now
     *   when it could not go out (nowhere to do it, bad parameters): the turn then ends on it, it never hangs
     */
    public function start(MessageEntity $parked, ToolPart $call, WorkspaceEntity $workspace, UserEntity $user): ?array;
}
