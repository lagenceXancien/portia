<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\CompleteSignInCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Infrastructure\OAuth\AuthorizationFlow;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;
use Mcp\Infrastructure\Sync\ToolSynchroniser;

class CompleteSignInCommandHandler
{
    public function __construct(
        private AuthorizationFlow $flow,
        private ToolSynchroniser $synchroniser,
    ) {}

    /**
     * @return ConnectionEntity The connection, ready -- or, if its tools
     *  could not be listed, carrying the reason.
     * @throws OAuthException Signing in could not be finished.
     */
    public function handle(CompleteSignInCommand $cmd): ConnectionEntity
    {
        $connection = $this->flow->complete($cmd->user, $cmd->query);

        try {
            $this->synchroniser->sync($connection);
        } catch (OAuthException | SyncFailedException) {
            // Signed in, but the tools could not be listed. The reason is
            // recorded on the connection.
        }

        return $connection;
    }
}
