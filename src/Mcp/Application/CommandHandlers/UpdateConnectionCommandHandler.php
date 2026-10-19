<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Mcp\Application\Commands\UpdateConnectionCommand;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Exceptions\ConnectionNotFoundException;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Services\HeaderValuesPolicy;
use Mcp\Infrastructure\Credentials\Credential;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\Exceptions\SignInRequiredException;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;

class UpdateConnectionCommandHandler
{
    public function __construct(
        private ConnectionRepositoryInterface $repo,
        private CredentialStore $credentials,
        private HeaderValuesPolicy $policy,
    ) {}

    /**
     * @throws ConnectionNotFoundException
     * @throws InvalidValueException
     * @throws CryptoException
     */
    public function handle(UpdateConnectionCommand $cmd): ConnectionEntity
    {
        $connection = $cmd->connection instanceof ConnectionEntity
            ? $cmd->connection : $this->repo->ofId($cmd->connection);

        if ($cmd->status) {
            $connection->setStatus($cmd->status);
        }

        if ($cmd->headers !== null) {
            try {
                $credential = $this->credentials->read($connection);
            } catch (SignInRequiredException) {
                // Unreadable: start over with just the new values.
                $credential = new Credential();
            }

            $connector = $connection->getConnector();
            $values = $this->policy->merge(
                $connector->getHeaderSpecs(),
                $credential->headers,
                $cmd->headers,
                $this->credentials->sharedHeaderNames($connector)
            );

            $this->credentials->write($connection, $credential->withHeaders($values));
        }

        return $connection;
    }
}
