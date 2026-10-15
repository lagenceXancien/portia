<?php

declare(strict_types=1);

namespace Watch\Domain\Notifications;

use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchDigestEntity;

interface WatchNotificationGatewayInterface
{
    public function deliverAlert(
        WatchAlertEntity $alert,
        string $channel,
        string $idempotencyKey,
    ): WatchNotificationReceipt;

    /**
     * Sends one message covering every critical signal of the same execution.
     * A rich official source can confirm a dozen critical claims in a single
     * run; one message per claim would bury the reader instead of warning them.
     *
     * @param non-empty-list<WatchAlertEntity> $alerts alerts of a single watch run
     */
    public function deliverAlertBatch(array $alerts, string $idempotencyKey): WatchNotificationReceipt;

    public function deliverDigest(
        WatchDigestEntity $digest,
        string $channel,
        string $idempotencyKey,
    ): WatchNotificationReceipt;
}
