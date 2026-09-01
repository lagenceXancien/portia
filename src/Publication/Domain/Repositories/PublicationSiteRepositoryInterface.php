<?php

declare(strict_types=1);

namespace Publication\Domain\Repositories;

use Publication\Domain\Entities\PublicationSiteEntity;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface PublicationSiteRepositoryInterface extends RepositoryInterface
{
    public function add(PublicationSiteEntity $site): static;

    public function ofId(Id $id): PublicationSiteEntity;

    public function first(): ?PublicationSiteEntity;
}
