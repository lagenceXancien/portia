<?php

declare(strict_types=1);

namespace Mcp\Domain\Repositories;

use Mcp\Domain\Entities\ToolEntity;
use Mcp\Domain\ValueObjects\ToolKey;
use Shared\Domain\Repositories\RepositoryInterface;

/**
 * Tools are created and removed through their connection, which owns them,
 * so there is no add() or remove() here -- only lookups.
 */
interface ToolRepositoryInterface extends RepositoryInterface
{
    /**
     * A tool by the name the model calls it, e.g. to resolve a call saved in
     * an earlier message.
     */
    public function ofKey(ToolKey $toolKey): ?ToolEntity;
}
