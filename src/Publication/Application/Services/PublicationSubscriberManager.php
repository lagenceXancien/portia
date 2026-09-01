<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Publication\Domain\Entities\PublicationSubscriberEntity;
use Publication\Domain\Repositories\PublicationSubscriberRepositoryInterface;

class PublicationSubscriberManager
{
    public function __construct(
        private PublicationSiteManager $sites,
        private PublicationSubscriberRepositoryInterface $subscribers,
        private PublicationMailer $mailer,
        private PublicationUrlGenerator $urls,
    ) {
    }

    public function subscribe(string $email, string $source = 'blog_form'): PublicationSubscriberEntity
    {
        $site = $this->sites->getOrCreate();
        $existing = $this->subscribers->byEmail($email, $site);

        if ($existing instanceof PublicationSubscriberEntity) {
            if ($existing->getStatus()->value === 'active') {
                return $existing;
            }

            if (in_array($existing->getStatus()->value, ['pending', 'unsubscribed'], true)) {
                $existing->restartConfirmation();
                $existing->setSource($source);
                $this->subscribers->add($existing)->flush();
                $this->mailer->sendConfirmation($site, $existing, $this->urls->confirmUrl($existing));
                return $existing;
            }

            return $existing;
        }

        $subscriber = new PublicationSubscriberEntity($site, $email);
        $subscriber->setSource($source);
        $this->subscribers->add($subscriber)->flush();
        $this->mailer->sendConfirmation($site, $subscriber, $this->urls->confirmUrl($subscriber));

        return $subscriber;
    }

    public function confirm(string $token): ?PublicationSubscriberEntity
    {
        $subscriber = $this->subscribers->byConfirmToken($token);
        if (!$subscriber instanceof PublicationSubscriberEntity) {
            return null;
        }

        $subscriber->confirm(new \DateTime());
        $this->subscribers->add($subscriber)->flush();

        return $subscriber;
    }

    public function unsubscribe(string $token): ?PublicationSubscriberEntity
    {
        $subscriber = $this->subscribers->byUnsubscribeToken($token);
        if (!$subscriber instanceof PublicationSubscriberEntity) {
            return null;
        }

        $subscriber->unsubscribe(new \DateTime());
        $this->subscribers->add($subscriber)->flush();

        return $subscriber;
    }
}
