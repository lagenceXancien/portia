<?php

declare(strict_types=1);

namespace Mcp\Infrastructure;

use Ai\Infrastructure\Services\Tools\ToolCollection;
use Application;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\Repositories\OAuthClientRepositoryInterface;
use Mcp\Domain\Repositories\OAuthStateRepositoryInterface;
use Mcp\Domain\Repositories\ViewRepositoryInterface;
use Mcp\Domain\Repositories\ToolRepositoryInterface;
use Mcp\Infrastructure\Repositories\DoctrineOrm\ConnectionRepository;
use Mcp\Infrastructure\Repositories\DoctrineOrm\ConnectorRepository;
use Mcp\Infrastructure\Repositories\DoctrineOrm\OAuthClientRepository;
use Mcp\Infrastructure\Repositories\DoctrineOrm\OAuthStateRepository;
use Mcp\Infrastructure\Repositories\DoctrineOrm\ToolRepository;
use Mcp\Infrastructure\Repositories\DoctrineOrm\ViewRepository;
use Mcp\Infrastructure\Tools\McpToolProvider;
use Override;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\BootstrapperInterface;

/**
 * Connectors: MCP servers whose tools the chat assistant can call.
 *
 * Must run after the Ai module's bootstrapper, since this module attaches
 * its tools to the tool collection that one builds.
 */
class McpModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(
        private Application $app,
        private ContainerInterface $container,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        $this->app
            ->set(ConnectorRepositoryInterface::class, ConnectorRepository::class)
            ->set(ConnectionRepositoryInterface::class, ConnectionRepository::class)
            ->set(ToolRepositoryInterface::class, ToolRepository::class)
            ->set(OAuthClientRepositoryInterface::class, OAuthClientRepository::class)
            ->set(OAuthStateRepositoryInterface::class, OAuthStateRepository::class)
            ->set(ViewRepositoryInterface::class, ViewRepository::class);

        // Resolved lazily: nothing is queried until a message needs tools.
        $this->container
            ->get(ToolCollection::class)
            ->addProvider(McpToolProvider::class);
    }
}
