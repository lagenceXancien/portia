<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Publication\Domain\Entities\PublicationPostEntity;
use Publication\Domain\Entities\PublicationSendEntity;
use Publication\Domain\Entities\PublicationSendRecipientEntity;
use Publication\Domain\Repositories\PublicationPostRepositoryInterface;
use Publication\Domain\Repositories\PublicationSendRecipientRepositoryInterface;
use Publication\Domain\Repositories\PublicationSendRepositoryInterface;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;
use Publication\Domain\ValueObjects\DeliveryMode;
use Publication\Domain\ValueObjects\SendStatus;
use Publication\Domain\ValueObjects\SubscriberStatus;

class PublicationPostPublisher
{
    public function __construct(
        private PublicationPostRepositoryInterface $posts,
        private PublicationSubscriberRepositoryInterface $subscribers,
        private PublicationSendRepositoryInterface $sends,
        private PublicationSendRecipientRepositoryInterface $recipients,
    ) {
    }

    public function publish(PublicationPostEntity $post): PublicationPostEntity
    {
        $post->publish(new \DateTime());
        $this->posts->add($post);

        if ($post->getDeliveryMode() === DeliveryMode::WEB_EMAIL && !$this->hasAnySend($post)) {
            $this->queueSendForPost($post);
        }

        $this->posts->flush();
        return $post;
    }

    public function schedule(PublicationPostEntity $post, \DateTimeInterface $scheduledAt): PublicationPostEntity
    {
        $post->schedule($scheduledAt);
        $this->posts->add($post)->flush();
        return $post;
    }

    public function queueSendForPost(PublicationPostEntity $post): PublicationSendEntity
    {
        $send = new PublicationSendEntity($post);
        $send->setScheduledAt($post->getScheduledAt());

        $this->sends->add($send);

        $activeSubscribers = $this->subscribers
            ->filterBySite($post->getSite())
            ->filterByStatus(SubscriberStatus::ACTIVE);

        $count = 0;
        foreach ($activeSubscribers as $subscriber) {
            $this->recipients->add(new PublicationSendRecipientEntity($send, $subscriber));
            $count++;
        }

        $send->setRecipientsCount($count);
        if ($count === 0) {
            $send->setStatus(SendStatus::COMPLETED);
            $send->complete(new \DateTime(), false);
        }

        return $send;
    }

    private function hasAnySend(PublicationPostEntity $post): bool
    {
        return $this->sends
            ->filterByPost($post)
            ->slice(0, 1)
            ->count() > 0;
    }
}
