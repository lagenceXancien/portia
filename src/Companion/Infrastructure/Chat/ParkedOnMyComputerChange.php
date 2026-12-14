<?php

declare(strict_types=1);

namespace Companion\Infrastructure\Chat;

use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\CallException;
use Ai\Infrastructure\Services\Tools\CallResponse;
use Ai\Infrastructure\Services\Tools\DeferredToolInterface;
use Companion\Infrastructure\CompanionStore;
use InvalidArgumentException;
use Override;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A change on the person's computer that parks the Chat's turn instead of holding the request (PR 8 lot 5b, 14/12):
 * offered when the person's page listens on the event server, which rings it when the computer is done.
 *
 * The turn parks on the call like on a question. Once the parked message is stored, start() sends the action to
 * the computer with the message and call it answers. The computer finishes, its person's channel is rung, and the
 * page that has the conversation open resumes the turn; normalizeAnswer() then reads the computer's result from the
 * action, never from what the page posted. The page can only stop waiting (`declined`, the card's button).
 */
final class ParkedOnMyComputerChange extends OnMyComputerChange implements DeferredToolInterface
{
    /** Never run by the agent loop: the call is interactive. */
    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        throw new CallException('This change on the computer runs once the turn is parked.');
    }

    #[Override]
    public function start(MessageEntity $parked, ToolPart $call, WorkspaceEntity $workspace, UserEntity $user): ?array
    {
        $prepared = $this->prepare($call->params);
        if (is_string($prepared)) {
            return ['status' => 'invalid', 'result' => $prepared];
        }
        // Only the person who asked for the turn, on their own computer: never whoever generated it in their stead.
        $requester = self::requesterOf($parked);
        if ($requester === null || !$requester->getId()->equals($user->getId()) || $this->forSomeoneElse($user)) {
            return ['status' => 'invalid', 'result' => self::NOT_THEIRS];
        }
        // Asked again now: the computer may have gone while the model wrote its call.
        $device = $this->store->onlineDeviceOf($requester);
        if ($device === null) {
            return ['status' => 'offline', 'result' => 'The computer is not connected right now, so nothing was done. Tell the user.'];
        }

        $conversation = $parked->getConversation();
        try {
            $this->store->enqueue(
                $device,
                $workspace,
                $user,
                (string) $conversation->getTitle()->value,
                $prepared['kind'],
                $prepared['args'],
                $conversation->getId()->getValue()->toString(),
                $parked->getId()->getValue()->toString(),
                $call->id,
            );
        } catch (Throwable) {
            return ['status' => 'failed', 'result' => 'The request could not be sent to the computer, so nothing was done. Tell the user.'];
        }

        return null;
    }

    /**
     * @param array<string,mixed> $answers ignored but for `declined`: the result is the computer's, read from the
     *   action this call sent
     * @throws InvalidArgumentException while the computer has not finished, or for an action of another conversation
     */
    #[Override]
    public function normalizeAnswer(ConversationEntity $conversation, ToolPart $call, array $answers): array
    {
        $declined = ($answers['declined'] ?? false) === true;
        $message = self::messageHolding($conversation, $call);
        $action = $message === null ? null : $this->store->actionForCall($message, $call->id);

        $elsewhere = $action !== null && (
            $action['workspace_id'] !== $conversation->getWorkspace()->getId()->getValue()->toString()
            || $action['conversation_id'] !== $conversation->getId()->getValue()->toString()
        );
        if ($elsewhere) {
            throw new InvalidArgumentException('This action belongs to another conversation.');
        }

        if ($action === null) {
            if (!$declined) {
                throw new InvalidArgumentException('The computer was not asked for this call.');
            }

            return ['status' => 'stopped', 'declined' => true, 'result' => 'The user stopped waiting before the request reached the computer, so nothing was done.'];
        }

        if (in_array($action['status'], ['pending', 'claimed'], true)) {
            if (!$declined) {
                throw new InvalidArgumentException('The computer has not finished this call yet.');
            }
            $stopped = $this->store->stopWaiting($action['id']);
            if ($stopped === CompanionStore::STOP_DROPPED) {
                return ['status' => 'stopped', 'declined' => true, 'result' => 'The user stopped waiting, so it was not done on the computer. Do not retry unless the user asks.'];
            }
            if ($stopped === CompanionStore::STOP_TAKEN) {
                return ['status' => 'stopped', 'declined' => true, 'result' => 'The user stopped waiting, but the computer had already taken the request: '
                    . 'it may have been done, and its result will not be shown here. Say so, and do not retry unless the user asks.'];
            }
            // Finished meanwhile: the real outcome.
            $action = $this->store->actionForCall((string) $message, $call->id) ?? $action;
        }

        return ['status' => $action['status'], 'result' => (string) self::outcomeText($action)];
    }

    /** The id of the conversation's message that holds this call, unanswered. */
    private static function messageHolding(ConversationEntity $conversation, ToolPart $call): ?string
    {
        foreach ($conversation->getMessages() as $message) {
            foreach ($message->getParts()->all() as $part) {
                if ($part instanceof ToolPart && $part->id === $call->id && $part->name === $call->name && $part->result === null) {
                    return $message->getId()->getValue()->toString();
                }
            }
        }

        return null;
    }
}
