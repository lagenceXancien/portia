<?php

declare(strict_types=1);

namespace Mcp\Application\Services;

use Category\Domain\Exceptions\CategoryNotFoundException;
use Category\Domain\Repositories\CategoryRepositoryInterface;
use Mcp\Application\Commands\CreateConnectorCommand;
use Mcp\Application\Commands\UpdateConnectorCommand;
use Mcp\Domain\Entities\ConnectorEntity;

/**
 * How a connector presents itself to members browsing for one: its tagline,
 * category, publisher, links, tool names and verified tick. Shared by create
 * and update, which carry these fields alike; each left null stays as it is.
 */
class ConnectorListing
{
    public function __construct(
        private CategoryRepositoryInterface $categories,
    ) {}

    /**
     * @throws CategoryNotFoundException
     */
    public function apply(
        ConnectorEntity $connector,
        CreateConnectorCommand|UpdateConnectorCommand $cmd,
    ): void {
        if ($cmd->tagline) {
            $connector->setTagline($cmd->tagline);
        }

        if ($cmd->publisher) {
            $connector->setPublisher($cmd->publisher);
        }

        if ($cmd->links) {
            $connector->setLinks($cmd->links);
        }

        if ($cmd->toolPreview) {
            $connector->setToolPreview($cmd->toolPreview);
        }

        if ($cmd->verification) {
            $connector->setVerification($cmd->verification);
        }

        if ($cmd->categoryId) {
            $connector->setCategory($this->categories->ofId($cmd->categoryId));
        } elseif ($cmd->removeCategory) {
            $connector->setCategory(null);
        }
    }
}
