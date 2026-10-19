<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\CreateConnectionCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectorDisabledException;
use Mcp\Domain\Exceptions\ConnectorNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\Services\HeaderValuesPolicy;
use Mcp\Infrastructure\Credentials\Credential;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;

class CreateConnectionCommandHandler
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ConnectorRepositoryInterface $connectors,
        private ConnectionRepositoryInterface $repo,
        private CredentialStore $credentials,
        private HeaderValuesPolicy $policy,
    ) {}

    /**
     * @throws ConnectorNotFoundException
     * @throws ConnectorDisabledException
     * @throws InvalidValueException The connector belongs to another
     *  workspace, or a header value is missing or invalid.
     * @throws CryptoException
     */
    public function handle(CreateConnectionCommand $cmd): ConnectionEntity
    {
        $connector = $cmd->connector instanceof Id
            ? $this->connectors->ofId($cmd->connector) : $cmd->connector;

        $ws = $cmd->workspace;
        $user = $cmd->user;

        if ($ws instanceof Id) {
            /** @var WorkspaceEntity */
            $ws = $this->dispatcher->dispatch(new ReadWorkspaceCommand($ws));
        }

        if ($user instanceof Id) {
            /** @var UserEntity */
            $user = $this->dispatcher->dispatch(new ReadUserCommand($user));
        }

        if (!$connector->isEnabled()) {
            throw new ConnectorDisabledException();
        }

        $owner = $connector->getWorkspace();

        if ($owner !== null && !$owner->getId()->equals($ws->getId())) {
            throw new InvalidValueException('This connector belongs to another workspace.');
        }

        $connection = $this->repo->ofUser($connector, $ws, $user);
        $credential = new Credential();

        if ($connection !== null) {
            try {
                $credential = $this->credentials->read($connection);
            } catch (SignInRequiredException) {
                // Unreadable: start over with just the new values.
            }
        }

        // Checked before anything is created, so a refused attempt leaves
        // nothing behind to collide with the next one.
        $values = $cmd->headers === null
            ? null
            : $this->policy->merge(
                $connector->getHeaderSpecs(),
                $credential->headers,
                $cmd->headers,
                $this->credentials->sharedHeaderNames($connector)
            );

        if ($connection === null) {
            $connection = new ConnectionEntity($connector, $ws, $user);
            $this->repo->add($connection);
        }

        if ($values !== null) {
            $this->credentials->write($connection, $credential->withHeaders($values));
        }

        return $connection;
    }
}
