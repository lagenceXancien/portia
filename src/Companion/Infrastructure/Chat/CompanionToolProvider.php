<?php

declare(strict_types=1);

namespace Companion\Infrastructure\Chat;

use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Companion\Infrastructure\CompanionStore;
use Override;

/**
 * Offers « on my computer » to the Chat only while the person's computer is linked and online, so the model never
 * sees a tool it could not use.
 */
final class CompanionToolProvider implements DynamicToolProviderInterface
{
    /** @var array<string,array<string,ToolInterface>> Per message. */
    private array $offered = [];

    public function __construct(private CompanionStore $store)
    {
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
        $device = $this->store->onlineDeviceOf($message->getOwner());
        if ($device === null) {
            return $this->offered[$id] = [];
        }

        // In a project's conversation, the folders filed in that project come first (24/11).
        $project = $message->getConversation()->getMeta('work_folder_id');
        $filed = is_string($project) && $project !== ''
            ? $this->store->projectPaths($message->getOwner(), $project, $device)
            : [];

        return $this->offered[$id] = [OnMyComputer::LOOKUP_KEY => new OnMyComputer($this->store, $device, $filed)];
    }

    /** The tool is not interactive: no parked turn ever resumes on it. */
    #[Override]
    public function find(string $key): ?ToolInterface
    {
        return null;
    }

    #[Override]
    public function owns(string $key): bool
    {
        return $key === OnMyComputer::LOOKUP_KEY;
    }
}
