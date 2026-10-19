<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\ConnectCommand;
use Mcp\Application\ConnectResult;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Exceptions\ConnectorDisabledException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\ValueObjects\AuthMode;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\AuthorizationFlow;
use Mcp\Infrastructure\OAuth\Exceptions\ClientIdRequiredException;
use Mcp\Infrastructure\OAuth\Exceptions\OAuthException;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Mcp\Infrastructure\Sync\Exceptions\SyncFailedException;
use Mcp\Infrastructure\Sync\ToolSynchroniser;

/**
 * Connect a user's connection: list its tools if it can already
 * authenticate, or start signing in if it cannot.
 */
class ConnectCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $repo,
        private CredentialStore $credentials,
        private ToolSynchroniser $synchroniser,
        private AuthorizationFlow $flow,
    ) {}

    /**
     * @throws ConnectionNotFoundException
     * @throws ConnectorDisabledException
     * @throws ClientIdRequiredException Signing in needs a client ID
     *  registered by hand.
     * @throws OAuthException Signing in could not be started.
     * @throws SyncFailedException The server could not be reached.
     */
    public function handle(ConnectCommand $cmd): ConnectResult
    {
        $connection = $cmd->connection instanceof ConnectionEntity
            ? $cmd->connection : $this->repo->ofId($cmd->connection);
        $connector = $connection->getConnector();

        if (!$connector->isEnabled()) {
            throw new ConnectorDisabledException();
        }

        // A connector that always needs signing in goes straight there.
        if ($connector->getAuthMode() === AuthMode::OAUTH && !$this->isSignedIn($connection)) {
            return ConnectResult::signIn($connection, $this->flow->start($connection));
        }

        try {
            return ConnectResult::connected($connection, $this->synchroniser->sync($connection));
        } catch (SignInRequiredException $e) {
            if (!$connector->usesOAuth()) {
                throw $e;
            }

            // Signing in on demand, or the token was refused.
            return ConnectResult::signIn($connection, $this->flow->start($connection, $e->challenge));
        }
    }

    private function isSignedIn(ConnectionEntity $connection): bool
    {
        try {
            return $this->credentials->read($connection)->isSignedIn();
        } catch (SignInRequiredException) {
            return false;
        }
    }
}
