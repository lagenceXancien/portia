<?php

declare(strict_types=1);

namespace Microsoft\Application\TreeImport;

use InvalidArgumentException;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * Reads the tree, finds the workspace and the operator, checks that the
 * operator owns the workspace, as SharePoint sources require, and opens
 * the library: everything that can refuse a run before it starts.
 */
final class TreeImportPreparation
{
    public function __construct(
        private TreeDefinitionReader $reader,
        private WorkspaceRepositoryInterface $workspaces,
        private UserRepositoryInterface $users,
        private SharePointTreeGatewayFactoryInterface $gateways,
    ) {
    }

    /**
     * @throws InvalidArgumentException when the tree file is not usable
     * @throws RuntimeException when the workspace, the operator or the library refuse the run
     */
    public function prepare(string $file, string $workspaceId, string $operatorEmail): TreeImportContext
    {
        $tree = $this->reader->read($file);
        $workspace = $this->workspaces->ofId(new Id($workspaceId));
        $operator = $this->users->ofEmail(new Email(trim($operatorEmail)));
        if (!$workspace->getOwner()->getId()->equals($operator->getId())) {
            throw new RuntimeException('--as must be the owner of the workspace, as SharePoint sources require.');
        }

        return new TreeImportContext($tree, $workspace, $operator, $this->gateways->open($tree, $workspace, $operator));
    }
}
