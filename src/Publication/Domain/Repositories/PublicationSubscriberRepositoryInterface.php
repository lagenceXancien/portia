<?php

declare(strict_types=1);

namespace Publication\Domain\Repositories;

use DateTimeInterface;
use Iterator;
use Publication\Domain\Entities\PublicationSiteEntity;
use Publication\Domain\Entities\PublicationSubscriberEntity;
use Publication\Domain\ValueObjects\SubscriberStatus;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;

interface PublicationSubscriberRepositoryInterface extends RepositoryInterface
{
    public function add(PublicationSubscriberEntity $subscriber): static;

    public function ofId(Id $id): PublicationSubscriberEntity;

    public function byEmail(string $email, ?PublicationSiteEntity $site = null): ?PublicationSubscriberEntity;

    public function byConfirmToken(string $token): ?PublicationSubscriberEntity;

    public function byUnsubscribeToken(string $token): ?PublicationSubscriberEntity;

    public function filterBySite(PublicationSiteEntity|Id $site): static;

    public function filterByStatus(SubscriberStatus $status): static;

    public function search(string $query): static;

    public function countConfirmedSince(DateTimeInterface $date): int;

    public function countUnsubscribedSince(DateTimeInterface $date): int;

    public function latest(int $limit = 20): Iterator;
}
