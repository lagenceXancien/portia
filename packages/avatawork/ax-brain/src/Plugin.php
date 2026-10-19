<?php

declare(strict_types=1);

namespace Avatawork\AxBrain;

use Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Plugin\Domain\Context;
use Plugin\Domain\PluginInterface;
use Psr\Container\ContainerInterface;
use Rag\Application\Services\WorkspaceKnowledgeAvailabilityService;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;

final readonly class Plugin implements PluginInterface
{
    /**
     * The availability service is taken from the container on first use: built
     * here, it pulled the SharePoint client and a dozen repositories into every
     * request, about 100 ms, for a guidance read only when a message is sent (27/09).
     */
    public function __construct(
        private ToolCollection $tools,
        private ?ServiceCollectionInterface $providers = null,
        private ?ContainerInterface $container = null,
    ) {
    }

    public function boot(Context $context): void
    {
        $this->tools->add(
            SearchWorkspaceKnowledge::LOOKUP_KEY,
            SearchWorkspaceKnowledge::class,
        );

        // Read lazily by the tool collection on every message, so registering
        // here — after the collection was built — is early enough.
        if ($this->providers !== null && $this->container !== null) {
            $container = $this->container;
            $this->providers->add(
                'ax-brain',
                new KnowledgeGuidance(
                    static fn (...$arguments) => $container
                        ->get(WorkspaceKnowledgeAvailabilityService::class)->status(...$arguments),
                    static fn (...$arguments) => $container
                        ->get(WorkspaceKnowledgeAvailabilityService::class)->readableTitles(...$arguments),
                ),
                DynamicToolProviderInterface::class,
            );
        }
    }
}
