<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use User\Domain\Entities\UserEntity;

/** Opens the gateway on a real library, through the services of the Microsoft module. */
final class SharePointTreeGateways
{
    public function __construct(
        private SharePointConnectionService $connections,
        private SharePointBindingRepositoryInterface $bindings,
    ) {
    }

    public function open(SharePointTarget $target, UserEntity $operator): SharePointTreeGatewayInterface
    {
        return new GraphSharePointTreeGateway($target, $operator, $this->connections, $this->bindings);
    }
}
