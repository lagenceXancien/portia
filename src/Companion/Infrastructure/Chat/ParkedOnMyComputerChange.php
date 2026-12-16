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
 * page that has the conversation open resumes the turn; answer() then reads the computer's result from the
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
            return ['status' => 'offline', 'result' => 'The computer is not connected right now, so nothing was done.'];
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
            return ['status' => 'failed', 'result' => 'The request could not be sent to the computer, so nothing was done.'];
        }

        return null;
    }

    /**
     * Never used: the resolver answers a deferred call with answer(), which knows the parked message.
     *
     * @throws InvalidArgumentException always
     */
    #[Override]
    public function normalizeAnswer(ConversationEntity $conversation, ToolPart $call, array $answers): array
    {
        throw new InvalidArgumentException('A change on the computer is answered with the message it is parked on.');
    }

    /**
     * @param array<string,mixed> $answers ignored but for `declined`: the result is the computer's, read from the
     *   action this call of this message sent
     * @throws InvalidArgumentException while the computer has not finished, or for an action of another conversation
     */
    #[Override]
    public function answer(MessageEntity $parked, ToolPart $call, array $answers): array
    {
        $declined = ($answers['declined'] ?? false) === true;
        $action = $this->actionOf($parked, $call);
        if ($action === null && !$declined) {
            throw new InvalidArgumentException('The computer was not asked for this call.');
        }
        if ($action !== null && in_array($action['status'], ['pending', 'claimed'], true) && !$declined) {
            throw new InvalidArgumentException('The computer has not finished this call yet.');
        }

        return $this->stopped($parked, $call, $action, [
            CompanionStore::STOP_DROPPED => 'The user stopped waiting, so it was not done on the computer. Do not retry unless the user asks.',
            CompanionStore::STOP_TAKEN => 'The user stopped waiting, but the computer had already taken the request: '
                . 'it may have been done, and its result will not be shown here. Say so, and do not retry unless the user asks.',
        ]);
    }

    #[Override]
    public function release(MessageEntity $parked, ToolPart $call): array
    {
        try {
            $action = $this->actionOf($parked, $call);
        } catch (InvalidArgumentException) {
            // Not this conversation's action: left alone.
            $action = null;
        }

        return $this->stopped($parked, $call, $action, [
            CompanionStore::STOP_DROPPED => 'The conversation moved on before the computer took the request, so it was not done.',
            CompanionStore::STOP_TAKEN => 'The conversation moved on while the computer had the request: it may have been done, '
                . 'and its result will not be shown here.',
        ]);
    }

    /**
     * The call's result once nobody waits for it any more: the computer's own when it finished, otherwise what
     * stopping it made of it, told with $said.
     *
     * @param null|array{id:string,status:string,decision:?string,output:?array,error:?string,taken:bool} $action
     * @param array<string,string> $said per CompanionStore::STOP_* but STOP_FINISHED
     * @return array<string,mixed>
     */
    private function stopped(MessageEntity $parked, ToolPart $call, ?array $action, array $said): array
    {
        if ($action === null) {
            return ['status' => 'stopped', 'declined' => true, 'result' => $said[CompanionStore::STOP_DROPPED]];
        }
        if (in_array($action['status'], ['pending', 'claimed'], true)) {
            $stopped = $this->store->stopWaiting($action['id']);
            if (isset($said[$stopped])) {
                return ['status' => 'stopped', 'declined' => true, 'result' => $said[$stopped]]
                    + ($stopped === CompanionStore::STOP_TAKEN ? ['may_have_run' => true] : []);
            }
            // Finished meanwhile: the real outcome.
            $action = $this->actionOf($parked, $call) ?? $action;
        }

        $ran = in_array($action['status'], ['done', 'failed'], true)
            || ($action['status'] === 'expired' && $action['taken']);

        return ['status' => $action['status'], 'result' => (string) self::outcomeText($action)]
            + ($ran ? ['may_have_run' => true] : []);
    }

    /**
     * The action this call of the parked message sent, as stored; null when none was sent.
     *
     * @return null|array{id:string,status:string,decision:?string,output:?array,error:?string,taken:bool}
     * @throws InvalidArgumentException for an action of another workspace or conversation
     */
    private function actionOf(MessageEntity $parked, ToolPart $call): ?array
    {
        $action = $this->store->actionForCall($parked->getId()->getValue()->toString(), $call->id);
        $conversation = $parked->getConversation();
        $elsewhere = $action !== null && (
            $action['workspace_id'] !== $conversation->getWorkspace()->getId()->getValue()->toString()
            || $action['conversation_id'] !== $conversation->getId()->getValue()->toString()
        );
        if ($elsewhere) {
            throw new InvalidArgumentException('This action belongs to another conversation.');
        }

        return $action;
    }
}
