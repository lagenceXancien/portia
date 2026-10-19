<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Throwable;
use Watch\Domain\Entities\WatchAlertEntity;
use Watch\Domain\Entities\WatchDigestEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Notifications\WatchNotificationGatewayInterface;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Watch\Domain\Repositories\WatchDigestRepositoryInterface;

final class WatchNotificationService
{
    /** The only channel grouped per execution; in-app alerts stay per signal. */
    private const BATCHED_CHANNEL = 'email';

    public function __construct(
        private WatchAlertRepositoryInterface $alerts,
        private WatchDigestRepositoryInterface $digests,
        private WatchNotificationGatewayInterface $gateway,
    ) {
    }

    /** @return array{delivered:int,failed:int,skipped:int} */
    public function deliverAlert(WatchAlertEntity $alert): array
    {
        return $this->deliver(
            $alert->getChannels(),
            $alert->getDeliveryState(),
            static fn(string $channel): bool => $alert->isDeliveredTo($channel),
            function (string $channel, string $key) use ($alert): string {
                return $this->gateway->deliverAlert($alert, $channel, $key)->reference;
            },
            function (string $channel, array $state, bool $delivered) use ($alert): void {
                $alert->recordDelivery($channel, $state, $delivered);
                $this->alerts->flush();
            },
            'alert:' . (string) $alert->getId(),
        );
    }

    /** @return array{delivered:int,failed:int,skipped:int} */
    public function deliverDigest(WatchDigestEntity $digest): array
    {
        return $this->deliver(
            $digest->getChannels(),
            $digest->getDeliveryState(),
            static fn(string $channel): bool => $digest->isDeliveredTo($channel),
            function (string $channel, string $key) use ($digest): string {
                return $this->gateway->deliverDigest($digest, $channel, $key)->reference;
            },
            function (string $channel, array $state, bool $delivered) use ($digest): void {
                $digest->recordDelivery($channel, $state, $delivered);
                $this->digests->flush();
            },
            'digest:' . (string) $digest->getId(),
        );
    }

    /**
     * A run delivers its in-app alerts one by one, because the interface ties
     * each alert to its signal for acknowledgement and feedback, but sends a
     * single e-mail covering every critical signal of that execution.
     *
     * @return array{delivered:int,failed:int,skipped:int}
     */
    public function deliverRunAlerts(WatchRunEntity $run): array
    {
        $alerts = [];
        foreach ($this->alerts->filterByRun($run) as $alert) {
            if ($alert instanceof WatchAlertEntity) {
                $alerts[] = $alert;
            }
        }

        return $this->deliverGroup($alerts, 'run:' . (string) $run->getId());
    }

    /** @return array{delivered:int,failed:int,skipped:int} */
    public function retryFailed(int $limit = 100): array
    {
        $report = ['delivered' => 0, 'failed' => 0, 'skipped' => 0];
        $byRun = [];
        foreach ($this->alerts->pendingDelivery($limit) as $alert) {
            if (!$alert instanceof WatchAlertEntity) {
                continue;
            }
            // Retrying a failed batch must not degrade into one mail per alert.
            $byRun[(string) $alert->getSignal()->getRun()->getId()][] = $alert;
        }
        foreach ($byRun as $runId => $alerts) {
            $report = $this->merge($report, $this->deliverGroup($alerts, 'run:' . $runId));
        }
        foreach ($this->digests->pendingDelivery($limit) as $digest) {
            $report = $this->merge($report, $this->deliverDigest($digest));
        }
        return $report;
    }

    /**
     * @param list<WatchAlertEntity> $alerts alerts belonging to a single run
     * @return array{delivered:int,failed:int,skipped:int}
     */
    private function deliverGroup(array $alerts, string $batchPrefix): array
    {
        $report = ['delivered' => 0, 'failed' => 0, 'skipped' => 0];
        $batched = [];
        foreach ($alerts as $alert) {
            foreach ($alert->getChannels() as $channel) {
                if ($channel !== self::BATCHED_CHANNEL) {
                    $report = $this->merge($report, $this->deliverChannel($alert, $channel));
                    continue;
                }
                if ($alert->isDeliveredTo($channel)) {
                    ++$report['skipped'];
                    continue;
                }
                $batched[] = $alert;
            }
        }

        if ($batched === []) {
            return $report;
        }

        $key = hash('sha256', $batchPrefix . ':' . self::BATCHED_CHANNEL);
        $state = static fn(WatchAlertEntity $alert): array => [
            'attempts' => (int) ($alert->getDeliveryState()[self::BATCHED_CHANNEL]['attempts'] ?? 0) + 1,
            'last_attempt_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'idempotency_key' => $key,
            'batch_size' => count($batched),
        ];

        try {
            $reference = $this->gateway->deliverAlertBatch($batched, $key)->reference;
            foreach ($batched as $alert) {
                $alert->recordDelivery(self::BATCHED_CHANNEL, $state($alert) + ['reference' => $reference], true);
                ++$report['delivered'];
            }
        } catch (Throwable $error) {
            foreach ($batched as $alert) {
                $alert->recordDelivery(self::BATCHED_CHANNEL, $state($alert) + [
                    'error_code' => strtolower(str_replace('\\', '_', $error::class)),
                    'retryable' => true,
                ], false);
                ++$report['failed'];
            }
        }
        $this->alerts->flush();

        return $report;
    }

    /** @return array{delivered:int,failed:int,skipped:int} */
    private function deliverChannel(WatchAlertEntity $alert, string $channel): array
    {
        return $this->deliver(
            [$channel],
            $alert->getDeliveryState(),
            static fn(string $name): bool => $alert->isDeliveredTo($name),
            function (string $name, string $key) use ($alert): string {
                return $this->gateway->deliverAlert($alert, $name, $key)->reference;
            },
            function (string $name, array $state, bool $delivered) use ($alert): void {
                $alert->recordDelivery($name, $state, $delivered);
                $this->alerts->flush();
            },
            'alert:' . (string) $alert->getId(),
        );
    }

    /**
     * @param non-empty-list<string> $channels
     * @param array<string,array<string,mixed>> $deliveryState
     * @param callable(string):bool $isDelivered
     * @param callable(string,string):string $send
     * @param callable(string,array<string,mixed>,bool):void $record
     * @return array{delivered:int,failed:int,skipped:int}
     */
    private function deliver(
        array $channels,
        array $deliveryState,
        callable $isDelivered,
        callable $send,
        callable $record,
        string $prefix,
    ): array {
        $report = ['delivered' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($channels as $channel) {
            if ($isDelivered($channel)) {
                ++$report['skipped'];
                continue;
            }
            $attempts = (int) ($deliveryState[$channel]['attempts'] ?? 0) + 1;
            $key = hash('sha256', $prefix . ':' . $channel);
            $state = [
                'attempts' => $attempts,
                'last_attempt_at' => (new DateTimeImmutable())->format(DATE_ATOM),
                'idempotency_key' => $key,
            ];
            try {
                $state['reference'] = $send($channel, $key);
                $record($channel, $state, true);
                ++$report['delivered'];
            } catch (Throwable $error) {
                $state['error_code'] = strtolower(str_replace('\\', '_', $error::class));
                $state['retryable'] = true;
                $record($channel, $state, false);
                ++$report['failed'];
            }
        }
        return $report;
    }

    /**
     * @param array{delivered:int,failed:int,skipped:int} $left
     * @param array{delivered:int,failed:int,skipped:int} $right
     * @return array{delivered:int,failed:int,skipped:int}
     */
    private function merge(array $left, array $right): array
    {
        return [
            'delivered' => $left['delivered'] + $right['delivered'],
            'failed' => $left['failed'] + $right['failed'],
            'skipped' => $left['skipped'] + $right['skipped'],
        ];
    }
}
