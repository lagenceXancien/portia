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
use Realtime\Application\RequestingPage;
use Realtime\Domain\Channel;
use Realtime\Domain\ChannelNamespace;

/**
 * Offers « on my computer » to the Chat only while the person's computer is linked and online, so the model never
 * sees a tool it could not use: `on_my_computer` to read, `on_my_computer_change` to change.
 *
 * A change parks the turn when the page that sent it listens on the event server (the server is on, the page says it
 * listens, and someone listens on `user:<their id>`), and holds the request otherwise, as before 14/12. A message already parked on a change is
 * offered the parked form whatever happens since, computer gone included, or its answer could not resolve it.
 *
 * Only ever the computer of the person who asked for the turn (the author of the message it answers), only when that
 * person sends this very request (RequestingPage, set by the Chat's request handler: nobody in a worker or the cron),
 * and only when the Chat calls tools as that person: a turn resumed from a parked answer is generated as the
 * conversation's owner, who in a shared conversation is someone else (review of 14/12). Such a turn is offered no
 * computer at all.
 */
final class CompanionToolProvider implements DynamicToolProviderInterface
{
    /** @var array<string,array<string,ToolInterface>> Per message. */
    private array $offered = [];

    public function __construct(
        private CompanionStore $store,
        private PresenceInterface $presence,
        private RequestingPage $page,
        #[Inject('config.realtime.enabled')]
        private bool $realtime = false,
    ) {
    }

    #[Override]
    public function getToolsForMessage(MessageEntity $message): iterable
    {
        // A temporary conversation leaves nothing behind, so it does not reach into a computer either.
        return $this->offered[(string) $message->getId()] ??= $message->getConversation()->isTemporary() ? [] : $this->toolsFor($message);
    }

    /**
     * Whether one person is all three: who asked for the turn ($requesterId), who sends this request (an editor
     * regenerating or answering the owner's turn is not), and whom the Chat calls tools as (the message's owner).
     */
    private function askedBy(MessageEntity $message, ?string $requesterId): bool
    {
        return $requesterId !== null && $requesterId === $this->page->senderId()
            && $requesterId === $message->getOwner()->getId()->getValue()->toString();
    }

    /** @return array<string,ToolInterface> */
    private function toolsFor(MessageEntity $message): array
    {
        $parked = self::parkedOnChange($message);
        $requester = ComputerTool::requesterOf($message);
        if (!$this->askedBy($message, $requester?->getId()->getValue()->toString())) {
            $requester = null; // no computer
        }
        $device = $requester === null ? null : $this->store->onlineDeviceOf($requester);
        if ($device === null || $requester === null) {
            $change = new ParkedOnMyComputerChange($this->store, null, [], null, null, $requester);

            return $parked ? [OnMyComputerChange::LOOKUP_KEY => $change] : [];
        }
        $requesterId = $requester->getId()->getValue()->toString();

        // In a project's conversation, the folders filed in that project come first (24/11). Anything but a project's
        // id finds none.
        $project = $message->getConversation()->getMeta('work_folder_id');
        $filed = is_string($project) ? $this->store->projectPaths($requester, $project, $device) : [];

        $change = $parked || $this->listens($requesterId)
            ? new ParkedOnMyComputerChange($this->store, $device, $filed, null, null, $requester)
            : new OnMyComputerChange($this->store, $device, $filed, null, null, $requester);

        return [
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

    /**
     * Whether the page that sent this turn listens, so a ring can wake it when the computer is done: it says so
     * itself, and the person is indeed listening. An API key, an automation or a page that does not listen never
     * says so, and keeps the request held as before.
     */
    private function listens(string $requesterId): bool
    {
        return $this->realtime && $this->page->listens()
            && $this->presence->isPresent(new Channel(ChannelNamespace::User, $requesterId));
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
