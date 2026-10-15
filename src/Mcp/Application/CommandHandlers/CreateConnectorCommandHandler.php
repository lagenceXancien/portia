<?php

declare(strict_types=1);

namespace Mcp\Application\CommandHandlers;

use Category\Domain\Exceptions\CategoryNotFoundException;
use Mcp\Application\Commands\CreateConnectorCommand;
use Mcp\Application\Services\ConnectorListing;
use Mcp\Application\Services\ConnectorSecrets;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Crypto\Exceptions\CryptoException;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;

class CreateConnectorCommandHandler
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ConnectorRepositoryInterface $repo,
        private ConnectorSecrets $secrets,
        private ConnectorListing $listing,
    ) {}

    /**
     * @throws InvalidValueException
     * @throws CryptoException No encryption key, and a secret to store.
     * @throws CategoryNotFoundException
     */
    public function handle(CreateConnectorCommand $cmd): ConnectorEntity
    {
        if ($cmd->slug !== null) {
            if ($this->repo->ofSlug($cmd->slug) !== null) {
                throw new InvalidValueException(sprintf(
                    'A catalogue connector "%s" already exists.',
                    $cmd->slug->value
                ));
            }

            $connector = ConnectorEntity::forCatalogue(
                $cmd->slug,
                $cmd->name,
                $cmd->serverUrl,
                $cmd->authMode
            );
        } else {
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

            if (!$ws || !$user) {
                throw new InvalidValueException(
                    'A connector needs either a catalogue slug or a workspace and the user adding it.'
                );
            }

            $connector = ConnectorEntity::forWorkspace(
                $ws,
                $user,
                $cmd->name,
                $cmd->serverUrl,
                $cmd->authMode
            );
        }

        if ($cmd->description) {
            $connector->setDescription($cmd->description);
        }

        if ($cmd->iconUrl) {
            $connector->setIconUrl($cmd->iconUrl);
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

        if ($cmd->oauthClientId && !$cmd->oauthClientId->isEmpty()) {
            $this->secrets->setOAuthClient($connector, $cmd->oauthClientId, $cmd->oauthClientSecret ?? '');
        } elseif ($connector->usesOAuth()) {
            $connector->useDynamicOAuthClient();
        }

        if ($cmd->sharedHeaders !== null) {
            $this->secrets->setSharedHeaders($connector, $cmd->sharedHeaders);
        }

        $this->repo->add($connector);
        return $connector;
    }
}
