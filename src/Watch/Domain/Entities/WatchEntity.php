<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Watch\Domain\Entities\Traits\WatchDefinitionState;
use Watch\Domain\Entities\Traits\WatchHealthState;
use Watch\Domain\Entities\Traits\WatchNotificationState;
use Watch\Domain\Entities\Traits\WatchOwnershipState;
use Watch\Domain\Entities\Traits\WatchReconfiguration;
use Watch\Domain\Entities\Traits\WatchScheduleState;
use Watch\Domain\Entities\Traits\WatchTimestampState;
use Watch\Domain\ValueObjects\WatchStatus;

#[ORM\Entity]
#[ORM\Table(name: 'watch')]
#[ORM\Index(columns: ['workspace_id', 'status'], name: 'IDX_WATCH_TENANT_STATUS')]
#[ORM\Index(columns: ['folder_id', 'status'], name: 'IDX_WATCH_FOLDER_STATUS')]
#[ORM\Index(columns: ['status', 'next_run_at'], name: 'IDX_WATCH_SCHEDULING')]
#[ORM\Index(columns: ['health', 'updated_at'], name: 'IDX_WATCH_HEALTH')]
#[ORM\Index(columns: ['owner_user_id'], name: 'IDX_WATCH_OWNER')]
#[ORM\Index(columns: ['digest_enabled', 'next_digest_at'], name: 'IDX_WATCH_DIGEST_SCHEDULING')]
#[ORM\UniqueConstraint(columns: ['legacy_web_monitor_id'], name: 'UNIQ_WATCH_LEGACY_MONITOR')]
class WatchEntity
{
    use WatchTimestampState;
    use WatchDefinitionState;
    use WatchNotificationState;
    use WatchScheduleState;
    use WatchHealthState;
    use WatchOwnershipState;
    use WatchReconfiguration;

    public function configureNotifications(bool $urgent, bool $digest, string $digestTime = '08:00'): self
    {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $digestTime) !== 1) {
            throw new InvalidArgumentException('L’heure du résumé doit être au format HH:MM.');
        }
        $this->notifyUrgent = $urgent;
        $this->digestEnabled = $digest;
        $this->digestTime = $digestTime;
        $this->nextDigestAt = $digest && $this->status === WatchStatus::ACTIVE
            ? $this->calculateNextDigestAt(new DateTimeImmutable())
            : null;
        $this->touch();
        return $this;
    }
}
