<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Publication\Domain\Entities\PublicationSendEntity;
use Publication\Domain\Repositories\PublicationSendRecipientRepositoryInterface;
use Publication\Domain\Repositories\PublicationSendRepositoryInterface;
use Publication\Domain\ValueObjects\SendRecipientStatus;
use Publication\Domain\ValueObjects\SendStatus;

class PublicationSendProcessor
{
    public function __construct(
        private PublicationSendRecipientRepositoryInterface $recipients,
        private PublicationSendRepositoryInterface $sends,
        private PublicationMailer $mailer,
        private PublicationUrlGenerator $urls,
    ) {
    }

    public function process(PublicationSendEntity $send, int $batchSize = 50): void
    {
        if ($send->getStatus() === SendStatus::COMPLETED || $send->getStatus() === SendStatus::FAILED) {
            return;
        }

        $send->start(new \DateTime());
        $site = $send->getPost()->getSite();
        $post = $send->getPost();

        $batch = $this->recipients
            ->filterBySend($send)
            ->filterByStatus(SendRecipientStatus::QUEUED)
            ->slice(0, $batchSize);

        foreach ($batch as $recipient) {
            $subscriber = $recipient->getSubscriber();
            $success = $this->mailer->sendPost(
                $site,
                $post,
                $subscriber,
                $this->urls->unsubscribeUrl($subscriber)
            );

            if ($success) {
                $recipient->markSent(new \DateTime());
                $send->incrementSentCount();
            } else {
                $recipient->markFailed('mail_transport_failed');
                $send->incrementFailedCount();
            }

            $this->recipients->add($recipient);
        }

        // Persist recipient statuses before counting remaining queued rows.
        $this->recipients->flush();

        $remaining = $this->recipients->countBySendAndStatus($send, SendRecipientStatus::QUEUED);

        if ($remaining > 0) {
            $send->setStatus(SendStatus::SENDING);
        } else {
            $hasFailures = $send->getFailedCount() > 0;
            if ($send->getSentCount() === 0 && $hasFailures) {
                $send->fail(new \DateTime());
            } else {
                $send->complete(new \DateTime(), $hasFailures);
            }
        }

        $this->sends->add($send)->flush();
    }
}
