<?php

declare(strict_types=1);

namespace Publication\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Publication\Application\Services\PublicationPostPublisher;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;

class PublishScheduledPosts
{
    public function __construct(
        private PublicationPostRepositoryInterface $posts,
        private PublicationPostPublisher $publisher,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $items = $this->posts
            ->scheduledDue(new \DateTimeImmutable('now'))
            ->slice(0, 20);

        foreach ($items as $post) {
            $this->publisher->publish($post);
        }
    }
}
