<?php

declare(strict_types=1);

namespace Publication\Domain\Repositories;

use DateTimeInterface;
use Iterator;
use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Entities\PublicationSendEntity;
use Publication\Domain\ValueObjects\SendStatus;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface PublicationSendRepositoryInterface extends RepositoryInterface
{
    public function add(PublicationSendEntity $send): static;

    public function ofId(Id $id): PublicationSendEntity;

    public function filterByPost(PublicationPostEntity|Id $post): static;

    public function filterByStatus(SendStatus $status): static;

    public function dueAt(DateTimeInterface $date): static;

    public function latest(int $limit = 20): Iterator;
}
