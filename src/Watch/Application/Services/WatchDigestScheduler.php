<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use Watch\Application\Intelligence\WatchDigestSynthesizer;
use Watch\Domain\Entities\WatchDigestEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Repositories\WatchDigestRepositoryInterface;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;

final class WatchDigestScheduler
{
    public function __construct(
        private WatchRepositoryInterface $watches,
        private WatchSignalRepositoryInterface $signals,
        private WatchDigestRepositoryInterface $digests,
        private WatchDigestSynthesizer $synthesizer,
        private WatchNotificationService $notifications,
    ) {
    }

    /** @return array{created:int,delivered:int,empty:int} */
    public function processDue(?DateTimeImmutable $now = null, int $limit = 100): array
    {
        $now ??= new DateTimeImmutable();
        $mapper = new WatchSignalCorroborationMapper();
        $report = ['created' => 0, 'delivered' => 0, 'empty' => 0];
        foreach ($this->watches->dueDigests($now, $limit) as $watch) {
            $nextDigestAt = $watch->getNextDigestAt() ?? $now;
            $scheduledAt = new DateTimeImmutable($nextDigestAt->format(DATE_ATOM));
            $zone = new DateTimeZone($watch->getTimezone());
            $windowEnd = $scheduledAt;
            $windowStart = $scheduledAt->setTimezone($zone)->modify('-1 day')->setTimezone(new DateTimeZone('UTC'));
            $digest = $this->digests->findWindow($watch, $windowStart, $windowEnd);
            if ($digest === null) {
                $entities = iterator_to_array($this->signals->forDigest($watch, $windowStart, $windowEnd), false);
                if ($entities === []) {
                    $watch->scheduleNextDigest($scheduledAt);
                    $this->watches->flush();
                    ++$report['empty'];
                    continue;
                }
                $digest = new WatchDigestEntity($watch, $windowStart, $windowEnd, $scheduledAt, $watch->getTimezone());
                $digest->render(
                    $this->synthesizer->synthesize($watch->getName(), array_map($mapper->map(...), $entities)),
                    array_map(static fn(WatchSignalEntity $signal): string => (string) $signal->getId(), $entities),
                );
                $this->digests->add($digest);
                ++$report['created'];
            }
            $watch->scheduleNextDigest($scheduledAt);
            $this->digests->flush();
            $delivery = $this->notifications->deliverDigest($digest);
            $report['delivered'] += $delivery['delivered'];
        }
        return $report;
    }
}
