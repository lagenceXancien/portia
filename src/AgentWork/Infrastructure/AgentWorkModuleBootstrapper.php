<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure;

use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Navigation\Item;
use Shared\Infrastructure\Navigation\Registry;

final class AgentWorkModuleBootstrapper implements BootstrapperInterface
{
    public function __construct(private Registry $navigation, private RuntimeProfile $profile, private \Shared\Infrastructure\Collections\ServiceCollectionInterface $services, private \Easy\EventDispatcher\Mapper\ArrayMapper $events) {}
    public function bootstrap(): void
    {
        // 11/11: the Agents a workspace's owner made go with the workspace.
        $this->events->addEventListener(\Workspace\Domain\Events\WorkspaceDeletingEvent::class, Listeners\DeleteWorkspaceAgents::class);
        $this->services->add('openai_agents', \AgentWork\Infrastructure\Privacy\AgentsPrivacyErasureAdapter::class, \User\Application\Privacy\ExternalPrivacyErasureAdapterInterface::class);
        // L'Agent est une capacité du chat : un outil que le LLM appelle quand il faut agir.
        $this->services->add('agents', \AgentWork\Infrastructure\Chat\AgentToolProvider::class, \Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface::class);
        // Les workflows se lancent et se suivent dans le Chat (lot 11 de « Projets ») : un projet ne lance rien.
        $this->services->add('workflows', \AgentWork\Infrastructure\Chat\WorkflowToolProvider::class, \Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface::class);
        // Follow-ups dynamiques proposés par le LLM et compilés côté serveur en actions UI exécutables.
        $this->services->add('follow_ups', \AgentWork\Infrastructure\Chat\FollowUpToolProvider::class, \Ai\Infrastructure\Services\Tools\DynamicToolProviderInterface::class);
        // Les routines d'Agent ont leur page, Routines, au menu.
        if ($this->profile->get('enabled', false) === true) { $this->navigation->item('app.build', new Item('/app/routines', 'Routines', 'repeat')); }
    }
}
