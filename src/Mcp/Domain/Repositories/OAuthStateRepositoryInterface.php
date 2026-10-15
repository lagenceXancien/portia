<?php

declare(strict_types=1);

namespace Mcp\Domain\Repositories;

use Mcp\Domain\Entities\OAuthStateEntity;
use Mcp\Domain\ValueObjects\StateToken;
use Shared\Domain\Repositories\RepositoryInterface;

interface OAuthStateRepositoryInterface extends RepositoryInterface
{
    public function add(OAuthStateEntity $state): static;

    public function remove(OAuthStateEntity $state): static;

    public function ofState(StateToken $state): ?OAuthStateEntity;
}
