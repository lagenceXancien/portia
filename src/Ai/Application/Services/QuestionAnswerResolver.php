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
                json_encode($handler->normalizeAnswer(
                    $conversation,
                    $tool,
                    $answers
                ))
            )
        ));

        return $message;
    }

    /**
     * Start the work a turn just parked on, when its tool does that work elsewhere ({@see DeferredToolInterface}).
     * Called once the parked message is saved, never before: the work could otherwise answer a turn that is not
     * stored yet.
     *
     * @return bool whether the call was resolved now (the work could not go out): the turn is then over, not parked
     */
    public function startDeferred(MessageEntity $message, WorkspaceEntity $workspace, UserEntity $user): bool
    {
        if ($message->getRole() !== MessageRole::ASSISTANT) {
            return false;
        }

        $parts = $message->getParts();
        $pending = $this->findPending($parts);
        if (count($pending) !== 1) {
            return false;
        }

        $call = $pending[0];
        $tool = $this->tools->find($call->name);
        if (!$tool instanceof DeferredToolInterface) {
            return false;
        }

        $result = $tool->start($message, $call, $workspace, $user);
        if ($result === null) {
            return false;
        }

        $message->setParts($parts->replaceToolById(
            $call->id,
            new ToolPart($call->id, $call->name, $call->params, 'result', json_encode($result))
        ));

        return true;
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
