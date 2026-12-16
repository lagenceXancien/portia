<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\DeferredToolInterface;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Writes a user's answers into the interactive tool call a turn is parked on.
 *
 * Shared by the two things that can resolve a call: answering it, which
 * resumes generation, and dismissing it, which does not. What a well-formed
 * answer looks like is the tool's business, not this one's -- see
 * {@see InteractiveToolInterface::normalizeAnswer()}.
 */
final class QuestionAnswerResolver
{
    /** The earlier answers to one message looked at when it is answered again. */
    public const MAX_SIBLINGS = 20;

    /** startDeferred(): the turn waits for its work, or there was nothing to start; nothing to save. */
    public const START_WAITING = 'waiting';
    /** startDeferred(): the work could not go out, the call has its result: the turn is over. */
    public const START_RESOLVED = 'resolved';
    /** startDeferred(): a dismiss answered the call meanwhile, and its result was replaced by the release's. */
    public const START_REWRITTEN = 'rewritten';

    public function __construct(
        private ToolCollection $tools,
    ) {}

    /**
     * @param array<string,mixed> $answers
     * @throws InvalidArgumentException
     */
    public function resolve(
        ConversationEntity $conversation,
        Id|MessageEntity $message,
        array $answers
    ): MessageEntity {
        $message = $message instanceof MessageEntity
            ? $message
            : $conversation->findMessage($message);

        if ($message->getRole() !== MessageRole::ASSISTANT) {
            throw new InvalidArgumentException(
                'Only an assistant message can be waiting on answers'
            );
        }

        // A tool offered by a provider (an MCP connection's « ask » tool) is only
        // known once this message's tools are listed; the resumed turn starts here.
        foreach ($this->tools->getToolsForMessage($message) as $_) {}

        $parts = $message->getParts();
        $pending = $this->findPending($parts);

        if (!$pending && $this->repairOrphans($message)) {
            // Parked on a tool that no longer exists. Nothing is left to
            // answer; the turn is simply released.
            return $message;
        }

        if (!$pending) {
            // Either nothing was asked, or it is already answered — a repeated
            // submission must not resolve anything a second time.
            throw new InvalidArgumentException(
                'This message is not waiting on any answers'
            );
        }

        if (count($pending) > 1) {
            // The agent loop suspends on one call per message. More than one
            // here means that invariant broke, and silently answering the first
            // would leave the rest dangling.
            throw new InvalidArgumentException(
                'Expected one pending interactive tool call, found '
                    . count($pending)
            );
        }

        $tool = $pending[0];

        /** @var InteractiveToolInterface $handler Guaranteed by findPending(). */
        $handler = $this->tools->find($tool->name);

        $message->setParts($parts->replaceToolById(
            $tool->id,
            new ToolPart(
                $tool->id,
                $tool->name,
                $tool->params,
                'result',
                json_encode($handler instanceof DeferredToolInterface
                    ? $handler->answer($message, $tool, $answers)
                    : $handler->normalizeAnswer($conversation, $tool, $answers))
            )
        ));

        return $message;
    }

    /**
     * Start the work a turn just parked on, when its tool does that work elsewhere ({@see DeferredToolInterface}).
     * Called once the parked message is saved, never before: the work could otherwise answer a turn that is not
     * stored yet.
     *
     * $reload reads the message again as stored. A dismiss can answer the call between the parked message's save and
     * this start (review of 14/12): read before, nothing starts for a call already answered; read after, work that
     * went out for a call answered meanwhile is released at once. When that release says the work may have run
     * (`may_have_run`: the computer had already taken it), its word replaces the dismiss's « not done » on the call;
     * otherwise the dismiss's result stays.
     *
     * @param callable(): void $reload refreshes $message from storage
     * @return string one of the START_* constants: what the caller saves, and whether the turn is over
     */
    public function startDeferred(MessageEntity $message, WorkspaceEntity $workspace, UserEntity $user, callable $reload): string
    {
        if ($message->getRole() !== MessageRole::ASSISTANT) {
            return self::START_WAITING;
        }

        $parts = $message->getParts();
        $pending = $this->findPending($parts);
        if (count($pending) !== 1) {
            return self::START_WAITING;
        }

        $call = $pending[0];
        $tool = $this->tools->find($call->name);
        if (!$tool instanceof DeferredToolInterface) {
            return self::START_WAITING;
        }

        $reload();
        if (!$this->stillWaiting($message, $call)) {
            return self::START_WAITING;
        }

        $result = $tool->start($message, $call, $workspace, $user);
        if ($result === null) {
            return $this->releaseIfAnsweredMeanwhile($message, $call, $tool, $reload);
        }

        $message->setParts($parts->replaceToolById(
            $call->id,
            new ToolPart($call->id, $call->name, $call->params, 'result', json_encode($result))
        ));

        return self::START_RESOLVED;
    }

    /**
     * Give the parked calls of $message whose work is done elsewhere their result when the conversation moves on
     * without them -- a new turn under the parked message, or its answer generated again -- so that work stops if it
     * has not begun, instead of running for a turn nobody waits for. Such a tool is only listed for its own message,
     * so it is looked up for it.
     *
     * @return bool whether anything was released
     */
    public function releaseDeferred(MessageEntity $message): bool
    {
        if ($message->getRole() !== MessageRole::ASSISTANT) {
            return false;
        }

        $parts = $message->getParts();
        $released = false;
        foreach ($parts->all() as $part) {
            if (!$part instanceof ToolPart || $part->state !== 'call' || $part->result !== null) {
                continue;
            }
            $tool = $this->tools->findForMessage($message, $part->name);
            if (!$tool instanceof DeferredToolInterface) {
                continue;
            }
            $parts = $parts->replaceToolById(
                $part->id,
                new ToolPart($part->id, $part->name, $part->params, 'result', json_encode($tool->release($message, $part)))
            );
            $released = true;
        }

        if ($released) {
            $message->setParts($parts);
        }

        return $released;
    }

    /**
     * Releases the parked answers to $question (releaseDeferred() on each) when it is answered again: the earlier
     * answers stay as branches, but none of them waits for its work any more. At most MAX_SIBLINGS answers are
     * looked at, the newest first.
     *
     * @return int how many answers had something released
     */
    public function releaseDeferredAnswersTo(MessageEntity $question): int
    {
        $answers = array_filter(
            iterator_to_array($question->getConversation()->getMessages(), false),
            static fn (MessageEntity $message): bool => $message->getRole() === MessageRole::ASSISTANT
                && $message->getParent()?->getId()->equals($question->getId()) === true
        );
        $newest = array_slice(array_reverse($answers), 0, self::MAX_SIBLINGS);

        return count(array_filter($newest, fn (MessageEntity $answer): bool => $this->releaseDeferred($answer)));
    }

    /**
     * After start(): a dismiss stored meanwhile answered the call, so the work that just went out is released. Its
     * result replaces the dismiss's when the work may have run (`may_have_run`).
     *
     * @param callable(): void $reload
     * @return string START_REWRITTEN when the call's result was replaced, START_WAITING otherwise
     */
    private function releaseIfAnsweredMeanwhile(
        MessageEntity $message,
        ToolPart $call,
        DeferredToolInterface $tool,
        callable $reload
    ): string {
        $reload();
        if ($this->stillWaiting($message, $call)) {
            return self::START_WAITING;
        }

        $outcome = $tool->release($message, $call);
        if (($outcome['may_have_run'] ?? false) !== true) {
            return self::START_WAITING;
        }
        $message->setParts($message->getParts()->replaceToolById(
            $call->id,
            new ToolPart($call->id, $call->name, $call->params, 'result', json_encode($outcome))
        ));

        return self::START_REWRITTEN;
    }

    /**
     * Whether $call is still unanswered on $message: read again after each reload, so never assumed unchanged.
     *
     * @phpstan-impure
     */
    private function stillWaiting(MessageEntity $message, ToolPart $call): bool
    {
        $same = static fn (ToolPart $part): bool => $part->id === $call->id && $part->name === $call->name;

        return array_filter($this->findPending($message->getParts()), $same) !== [];
    }

    /**
     * Release a turn parked on a tool that can no longer be found -- its
     * plugin uninstalled, its connector deleted, the plan that offered it
     * changed. Without this the conversation would wait forever on a call
     * nobody can answer, and every provider refuses a history holding a
     * call with no result.
     *
     * Each such call gets a result saying the tool is gone, which the model
     * reads like any other. Calls that are answered, or still answerable,
     * are left alone.
     *
     * @return bool Whether anything was repaired.
     */
    public function repairOrphans(MessageEntity $message): bool
    {
        if ($message->getRole() !== MessageRole::ASSISTANT) {
            return false;
        }

        $parts = $message->getParts();
        $orphans = $this->findOrphaned($parts);

        foreach ($orphans as $orphan) {
            $parts = $parts->replaceToolById(
                $orphan->id,
                new ToolPart(
                    $orphan->id,
                    $orphan->name,
                    $orphan->params,
                    'result',
                    json_encode([
                        'unavailable' => true,
                        'message' => 'This tool is no longer available, so '
                            . 'the call was not made.',
                    ])
                )
            );
        }

        if ($orphans) {
            $message->setParts($parts);
        }

        return $orphans !== [];
    }

    /**
     * Tool calls left without a result whose tool cannot be found at all.
     *
     * @return ToolPart[]
     */
    public function findOrphaned(PartCollection $parts): array
    {
        $orphans = [];

        foreach ($parts->all() as $part) {
            if (
                $part instanceof ToolPart
                && $part->state === 'call'
                && $part->result === null
                && $this->tools->find($part->name) === null
            ) {
                $orphans[] = $part;
            }
        }

        return $orphans;
    }

    /**
     * Tool calls left waiting on the user.
     *
     * @return ToolPart[]
     */
    public function findPending(PartCollection $parts): array
    {
        $pending = [];

        foreach ($parts->all() as $part) {
            if (!$part instanceof ToolPart) {
                continue;
            }

            if ($part->state !== 'call' || $part->result !== null) {
                continue;
            }

            if ($this->tools->find($part->name) instanceof InteractiveToolInterface) {
                $pending[] = $part;
            }
        }

        return $pending;
    }
}
