<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\Repositories\PublicationSendRepositoryInterface;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;
use Publication\Domain\ValueObjects\PostStatus;

class PublicationStatsService
{
    public function __construct(
        private PublicationPostRepositoryInterface $posts,
        private PublicationSubscriberRepositoryInterface $subscribers,
        private PublicationSendRepositoryInterface $sends,
    ) {
    }

    public function getDashboardStats(): array
    {
        $now = new \DateTimeImmutable('now');

        return [
            'total_posts' => $this->posts->filterByStatus(PostStatus::PUBLISHED)->count(),
            'draft_posts' => $this->posts->filterByStatus(PostStatus::DRAFT)->count(),
            'scheduled_posts' => $this->posts->filterByStatus(PostStatus::SCHEDULED)->count(),
            'total_subscribers' => $this->subscribers->count(),
            'new_subscribers_7d' => $this->subscribers->countConfirmedSince($now->sub(new \DateInterval('P7D'))),
            'new_subscribers_30d' => $this->subscribers->countConfirmedSince($now->sub(new \DateInterval('P30D'))),
            'unsubscribes_30d' => $this->subscribers->countUnsubscribedSince($now->sub(new \DateInterval('P30D'))),
            'total_sends' => $this->sends->count(),
        ];
    }
}
