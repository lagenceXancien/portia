<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\MessageRole;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\InteractiveToolInterface;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;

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

    /** The action being carried out: found again later, nobody knows whether it was made. */
    private const UNDER_WAY = 'answer_under_way';

    /**
     * Several actions may wait for a yes or a no together: $answers['calls'] then holds one answer per call. $save
     * writes what is known so far, before each action: a server that stops in between never makes one twice.
     *
     * @param array<string,mixed> $answers
     * @throws InvalidArgumentException
     */
    public function resolve(
        ConversationEntity $conversation,
        Id|MessageEntity $message,
        array $answers,
        ?\Closure $save = null,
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

        $isDismissed = ($answers['declined'] ?? false) === true;
        $given = (array) ($answers['calls'] ?? []);
        foreach (count($pending) > 1 && !$isDismissed ? $pending : [] as $tool) {
            if (!is_array($given[$tool->id] ?? null)) {
                throw new InvalidArgumentException('Each action waiting for a yes or a no needs its answer');
            }
        }

        $cut = $message->getMeta(self::UNDER_WAY);
        foreach ($pending as $tool) {
            /** @var InteractiveToolInterface $handler Guaranteed by findPending(). */
            $handler = $this->tools->find($tool->name);
            $answer = is_array($given[$tool->id] ?? null) ? $given[$tool->id] : $answers;
            if ($cut === $tool->id) {
                $result = [
                    'approved' => true,
                    'error' => 'The server stopped while this was being done: it may have been done or not. '
                        . 'Check before doing it again, and say so to the person.',
                ];
            } else {
                $message->addMeta(self::UNDER_WAY, $tool->id);
                $save === null || $save();
                $result = $handler->normalizeAnswer($conversation, $tool, $answer);
            }
            $message->setParts($message->getParts()->replaceToolById($tool->id, new ToolPart(
                $tool->id,
                $tool->name,
                $tool->params,
                'result',
                (string) json_encode($result),
            )));
        }
        $message->removeMeta(self::UNDER_WAY);

        return $message;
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
