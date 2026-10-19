<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\MessageEntity;

/**
 * A source of tools that are not known until a message is being answered --
 * tools that belong to a user rather than to the application, like those of
 * the servers a user has connected.
 *
 * Registered on the {@see ToolCollection}, which offers these tools after
 * its own and resolves their keys through the provider that owns them. The
 * six message services never know the difference.
 */
interface DynamicToolProviderInterface
{
    /**
     * The tools to offer for this message, keyed by the name the model sees.
     *
     * Called more than once per message by some message services, so an
     * implementation should work the list out once and reuse it.
     *
     * @return iterable<string,ToolInterface>
     */
    public function getToolsForMessage(MessageEntity $message): iterable;

    /**
     * Resolve a key with no message in hand -- when a turn parked on one of
     * these tools is resumed in a later request.
     */
    public function find(string $key): ?ToolInterface;

    /**
     * Whether a key could be this provider's at all: a cheap check that
     * spares the application's own tools a lookup.
     */
    public function owns(string $key): bool;
}
