<?php

declare(strict_types=1);

namespace Mcp\Domain\Repositories;

use Ai\Domain\Entities\ConversationEntity;
use Mcp\Domain\Entities\ViewEntity;
use Mcp\Domain\Exceptions\ViewNotFoundException;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface ViewRepositoryInterface extends RepositoryInterface
{
    public function add(ViewEntity $view): static;

    /**
     * @throws ViewNotFoundException
     */
    public function ofId(Id $id): ViewEntity;

    /**
     * Views in the conversation whose interface has told the model
     * something, most recently updated first.
     *
     * @return list<ViewEntity>
     */
    public function withContext(ConversationEntity $conversation, int $limit): array;
}
