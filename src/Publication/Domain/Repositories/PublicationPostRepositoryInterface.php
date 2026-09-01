<?php

declare(strict_types=1);

namespace Publication\Domain\Repositories;

use DateTimeInterface;
use Iterator;
use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Entities\PublicationSiteEntity;
use Publication\Domain\ValueObjects\PostStatus;
use Publication\Domain\ValueObjects\PostType;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface PublicationPostRepositoryInterface extends RepositoryInterface
{
    public function add(PublicationPostEntity $post): static;

    public function remove(PublicationPostEntity $post): static;

    public function ofId(Id $id): PublicationPostEntity;

    public function bySlug(string $slug): PublicationPostEntity;

    public function filterBySite(PublicationSiteEntity|Id $site): static;

    public function filterByStatus(PostStatus $status): static;

    public function filterByType(PostType $type): static;

    public function search(string $query): static;

    public function scheduledDue(DateTimeInterface $date): static;

    public function latest(int $limit = 20): Iterator;

    public function latestPublished(int $limit = 20): Iterator;
}
