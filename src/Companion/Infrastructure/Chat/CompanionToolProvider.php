<?php

declare(strict_types=1);

namespace Companion\Infrastructure\Chat;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Companion\Infrastructure\CompanionStore;
use Easy\Container\Attributes\Inject;
use Override;
use Realtime\Application\PresenceInterface;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;
use User\Domain\Entities\UserEntity;

/**
 * Offers « on my computer » to the Chat only while the person's computer is linked and online, so the model never
 * sees a tool it could not use: `on_my_computer` to read, `on_my_computer_change` to change.
 *
 * A change parks the turn when the person's page listens on the event server (the server is on and someone listens
 * on `user:<their id>`), and holds the request otherwise, as before 14/12. A message already parked on a change is
 * offered the parked form whatever happens since, computer gone included, or its answer could not resolve it.
 *
 * Only ever the computer of the person who asked for the turn (the author of the message it answers), and only when
 * the Chat calls tools as that person: a turn resumed from a parked answer is generated as the conversation's owner,
 * who in a shared conversation is someone else (review of 14/12). Such a turn is offered no computer at all.
 */
final class CompanionToolProvider implements DynamicToolProviderInterface
{
    /** @var array<string,array<string,ToolInterface>> Per message. */
    private array $offered = [];

    public function __construct(
        private CompanionStore $store,
        private PresenceInterface $presence,
        #[Inject('config.realtime.enabled')]
        private bool $realtime = false,
    ) {
    }

    #[Override]
    public function getToolsForMessage(MessageEntity $message): iterable
    {
        $id = (string) $message->getId();
        if (isset($this->offered[$id])) {
            return $this->offered[$id];
        }
        // A temporary conversation leaves nothing behind, so it does not reach into a computer either.
        if ($message->getConversation()->isTemporary()) {
            return $this->offered[$id] = [];
        }
        $parked = self::parkedOnChange($message);
        // The tools are called as the message's owner (its author, or the conversation's owner on a resumed turn).
        $requester = ComputerTool::requesterOf($message);
        $device = $requester !== null && $requester->getId()->equals($message->getOwner()->getId())
            ? $this->store->onlineDeviceOf($requester)
            : null;
        if ($device === null || $requester === null) {
            return $this->offered[$id] = $parked
                ? [OnMyComputerChange::LOOKUP_KEY => new ParkedOnMyComputerChange($this->store, null)]
                : [];
        }

        // In a project's conversation, the folders filed in that project come first (24/11).
        $project = $message->getConversation()->getMeta('work_folder_id');
        $filed = is_string($project) && $project !== ''
            ? $this->store->projectPaths($requester, $project, $device)
            : [];

        $change = $parked || $this->listens($requester)
            ? new ParkedOnMyComputerChange($this->store, $device, $filed, null, null, $requester)
            : new OnMyComputerChange($this->store, $device, $filed, null, null, $requester);

        return $this->offered[$id] = [
            OnMyComputer::LOOKUP_KEY => new OnMyComputer($this->store, $device, $filed, null, null, $requester),
            OnMyComputerChange::LOOKUP_KEY => $change,
        ];
    }

    /** A parked turn resumes in a request that lists the parked message's tools first: no lookup without one. */
    #[Override]
    public function find(string $key): ?ToolInterface
    {
        return null;
    }

    #[Override]
    public function owns(string $key): bool
    {
        return in_array($key, [OnMyComputer::LOOKUP_KEY, OnMyComputerChange::LOOKUP_KEY], true);
    }

    /** Whether a page of this person listens, so something can wake a parked turn when the computer is done. */
    private function listens(UserEntity $requester): bool
    {
        return $this->realtime && $this->presence->isPresent(
            new Channel(ChannelNamespace::User, $requester->getId()->getValue()->toString())
        );
    }

    /** Whether this message holds a change on the computer still waiting for its result. */
    private static function parkedOnChange(MessageEntity $message): bool
    {
        foreach ($message->getParts()->all() as $part) {
            if ($part instanceof ToolPart && $part->name === OnMyComputerChange::LOOKUP_KEY && $part->state === 'call' && $part->result === null) {
                return true;
            }
        }

        return false;
    }
}
