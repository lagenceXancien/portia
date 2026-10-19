<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Category\Domain\Exceptions\CategoryNotFoundException;
use Mcp\Application\Commands\UpdateConnectorCommand;
use Mcp\Application\Services\ConnectorListing;
use Mcp\Application\Services\ConnectorSecrets;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\ValueObjects\SessionId;
use Mcp\Domain\ValueObjects\StateMessage;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;

class UpdateConnectorCommandHandler
{
    public function __construct(
        private ConnectorRepositoryInterface $repo,
        private ConnectionRepositoryInterface $connections,
        private ConnectorSecrets $secrets,
        private CredentialStore $credentials,
        private ConnectorListing $listing,
    ) {}

    /**
     * @throws ConnectorNotFoundException
     * @throws InvalidValueException
     * @throws CryptoException
     * @throws CategoryNotFoundException
     */
    public function handle(UpdateConnectorCommand $cmd): ConnectorEntity
    {
        $connector = $cmd->connector instanceof ConnectorEntity
            ? $cmd->connector : $this->repo->ofId($cmd->connector);

        if ($cmd->name) {
            $connector->setName($cmd->name);
        }

        if ($cmd->description) {
            $connector->setDescription($cmd->description);
        }

        if ($cmd->iconUrl) {
            $connector->setIconUrl($cmd->iconUrl);
        }

        if ($cmd->authMode) {
            $connector->setAuthMode($cmd->authMode);

            if ($connector->usesOAuth() && $connector->getOAuthClientMode() === null) {
                $connector->useDynamicOAuthClient();
            }
        }

        if ($cmd->headerSpecs) {
            $connector->setHeaderSpecs($cmd->headerSpecs);
        }

        if ($cmd->oauthScopes) {
            $connector->setOAuthScopes($cmd->oauthScopes);
        }

        $this->listing->apply($connector, $cmd);

        if ($cmd->maxTools) {
            $connector->setMaxTools($cmd->maxTools);
        }

        if ($cmd->status) {
            $connector->setStatus($cmd->status);
        }

        if ($cmd->oauthClientId) {
            $this->secrets->setOAuthClient($connector, $cmd->oauthClientId, $cmd->oauthClientSecret);
        }

        if ($cmd->sharedHeaders !== null) {
            $this->secrets->setSharedHeaders($connector, $cmd->sharedHeaders);
        }

        if ($cmd->serverUrl && $cmd->serverUrl->value !== $connector->getServerUrl()->value) {
            $connector->setServerUrl($cmd->serverUrl);
            $this->forgetSignIns($connector);
        }

        return $connector;
    }

    /**
     * Tokens are issued for one server address. Once the address changes,
     * every user's tokens -- and sessions -- belong to a different server.
     */
    private function forgetSignIns(ConnectorEntity $connector): void
    {
        /** @var ConnectionEntity $connection */
        foreach ($this->connections->filterByConnector($connector) as $connection) {
            $connection->setSessionId(new SessionId());

            try {
                $credential = $this->credentials->read($connection);
            } catch (SignInRequiredException) {
                continue;
            }

            if ($credential->isSignedIn()) {
                $this->credentials->write($connection, $credential->withoutTokens());
                $connection->markNeedsAuth(new StateMessage(
                    'The connector\'s address changed. Sign in again.'
                ));
            }
        }
    }
}
