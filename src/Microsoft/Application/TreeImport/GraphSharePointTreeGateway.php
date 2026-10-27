<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/** The gateway on a real library, through the services of the Microsoft module. */
final class GraphSharePointTreeGateway implements SharePointTreeGatewayInterface
{
    public function __construct(
        private SharePointTarget $target,
        private UserEntity $operator,
        private SharePointConnectionService $connections,
        private SharePointBindingRepositoryInterface $bindings,
    ) {
    }

    public function existingBindings(): array
    {
        $site = $this->target->drive->getSite();

        return array_values(array_filter(
            $this->bindings->listForWorkspaceSite($site->getWorkspace()->getId(), $site->getId()),
            static fn (SharePointBindingEntity $binding): bool => $binding->getState()
                === SharePointResourceState::ACTIVE,
        ));
    }

    public function bind(WorkFolderEntity $folder, string $itemId, string $sharePointPath): SharePointBindingEntity
    {
        return $this->connections->bind(
            $this->operator,
            $folder,
            $this->target->drive,
            $this->target->context,
            $itemId,
            $sharePointPath,
            false,
        );
    }
}
