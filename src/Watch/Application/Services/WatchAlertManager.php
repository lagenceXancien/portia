<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\ValueObjects\WatchSignalDisposition;

final class WatchAlertManager
{
    public function __construct(private WatchAlertRepositoryInterface $alerts)
    {
    }

    public function ensureForSignal(WatchSignalEntity $signal): ?WatchAlertEntity
    {
        if ($signal->getDisposition() !== WatchSignalDisposition::IMMEDIATE) {
            return null;
        }
        $existing = $this->alerts->findBySignal($signal);
        if ($existing !== null) {
            return $existing;
        }
        return $this->createForSignal($signal) ?? $this->alerts->findActiveSemantic(
            $signal->getWatch(),
            $signal->getSemanticKey(),
            new DateTimeImmutable(),
        );
    }

    public function createForSignal(WatchSignalEntity $signal): ?WatchAlertEntity
    {
        if (
            $signal->getDisposition() !== WatchSignalDisposition::IMMEDIATE
            || $this->alerts->findBySignal($signal) !== null
        ) {
            return null;
        }
        $watch = $signal->getWatch();
        if ($this->alerts->findActiveSemantic($watch, $signal->getSemanticKey(), new DateTimeImmutable()) !== null) {
            return null;
        }
        $channels = $watch->shouldNotifyUrgent() ? ['internal', 'email'] : ['internal'];
        $alert = new WatchAlertEntity($watch, $signal, $channels);
        $this->alerts->add($alert)->flush();
        return $alert;
    }
}
