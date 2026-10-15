<?php

declare(strict_types=1);

namespace Mcp\Application\Commands;

use Mcp\Application\CommandHandlers\CompleteSignInCommandHandler;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Domain\Entities\UserEntity;

/**
 * Finish signing in to a connector, from the parameters the authorization
 * server sent the user back with, and list its tools.
 */
#[Handler(CompleteSignInCommandHandler::class)]
class CompleteSignInCommand
{
    /**
     * @param UserEntity $user The user signed in to this site now.
     * @param array<string,mixed> $query The callback's query parameters.
     */
    public function __construct(
        public readonly UserEntity $user,
        public readonly array $query,
    ) {
    }
}
