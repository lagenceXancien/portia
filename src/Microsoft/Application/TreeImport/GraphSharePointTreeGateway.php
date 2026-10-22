<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/** The gateway on a real library, through Graph and the services of the Microsoft module. */
final class GraphSharePointTreeGateway implements SharePointTreeGatewayInterface
{
    public function __construct(
        private SharePointTarget $target,
        private UserEntity $operator,
        private SharePointPathResolver $paths,
        private SharePointTreeServices $services,
    ) {
    }

    public function describe(): string
    {
        return sprintf(
            'site %s, library "%s" (%s)',
            $this->target->site->getWebUrl(),
            $this->target->drive->getDisplayName(),
            $this->target->drive->getDriveId(),
        );
    }

    public function folderItemId(string $sharePointPath): string
    {
        return $this->paths->folderItemId($sharePointPath);
    }

    public function existingBindings(): array
    {
        $workspaceId = $this->target->site->getWorkspace()->getId();

        return array_values(array_filter(
            $this->services->bindings->listForWorkspaceSite($workspaceId, $this->target->site->getId()),
            static fn (SharePointBindingEntity $binding): bool => $binding->getState()->value === 'active',
        ));
    }

    public function bind(WorkFolderEntity $folder, string $itemId, string $sharePointPath): SharePointBindingEntity
    {
        return $this->services->connections->bind(
            $this->operator,
            $folder,
            $this->target->drive,
            $this->target->context,
            $itemId,
            $sharePointPath,
            false,
        );
    }

    public function synchronize(SharePointBindingEntity $binding, string $name): SharePointSourceScopeEntity
    {
        $workspaceId = $binding->getWorkspace()->getId();
        $source = $this->services->sources->findForBinding($workspaceId, $binding);
        if ($source === null) {
            $source = new SharePointSourceScopeEntity($binding, $name);
            $this->services->sources->add($source);
            $this->services->entities->flush();
        }
        $this->services->synchronization->synchronize($source);

        return $source;
    }
}
