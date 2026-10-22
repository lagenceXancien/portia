<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use Doctrine\ORM\EntityManagerInterface;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Application\SharePoint\SharePointSourceSynchronizationService;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;

/** The services of the Microsoft module the tree import writes through. */
final class SharePointTreeServices
{
    public function __construct(
        public readonly SharePointConnectionService $connections,
        public readonly SharePointBindingRepositoryInterface $bindings,
        public readonly SharePointSourceScopeRepositoryInterface $sources,
        public readonly SharePointSourceSynchronizationService $synchronization,
        public readonly EntityManagerInterface $entities,
    ) {
    }
}
