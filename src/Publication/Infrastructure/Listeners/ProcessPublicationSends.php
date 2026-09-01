<?php

declare(strict_types=1);

namespace Publication\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Publication\Application\Services\PublicationSendProcessor;
use Publication\Domain\Repositories\PublicationSendRepositoryInterface;
use Publication\Domain\ValueObjects\SendStatus;

class ProcessPublicationSends
{
    public function __construct(
        private PublicationSendRepositoryInterface $sends,
        private PublicationSendProcessor $processor,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $due = [];

        foreach ([SendStatus::QUEUED, SendStatus::SENDING] as $status) {
            foreach (
                $this->sends
                    ->filterByStatus($status)
                    ->dueAt(new \DateTimeImmutable('now'))
                    ->slice(0, 10) as $send
            ) {
                $due[] = $send;
            }
        }

        foreach ($due as $send) {
            $this->processor->process($send);
        }
    }
}
