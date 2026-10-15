<?php

declare(strict_types=1);

namespace Mcp\Domain\Repositories;

use Mcp\Domain\Entities\OAuthClientEntity;
use Mcp\Domain\ValueObjects\Issuer;
use Shared\Domain\Repositories\RepositoryInterface;

interface OAuthClientRepositoryInterface extends RepositoryInterface
{
    public function add(OAuthClientEntity $client): static;

    public function ofIssuer(Issuer $issuer): ?OAuthClientEntity;
}
