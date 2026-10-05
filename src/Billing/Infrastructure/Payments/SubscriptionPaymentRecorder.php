<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Application\Commands\ReadSubscriptionCommand;
use Billing\Application\Commands\RecordSubscriptionPaymentCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Domain\ValueObjects\SubscriptionPaymentOutcome;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * Records, from a provider webhook, whether a subscription charge was paid
 * (C2-30). Unknown subscriptions are ignored: the provider also notifies
 * charges of subscriptions that were never completed here.
 */
final class SubscriptionPaymentRecorder
{
    public const PAID = 'paid';
    public const FAILED = 'failed';

    public function __construct(private Dispatcher $dispatcher)
    {
    }

    /**
     * @param mixed $externalId The subscription id as the provider sent it
     * @param self::PAID|self::FAILED $outcome
     */
    public function record(string $gateway, mixed $externalId, string $outcome): void
    {
        if (!is_string($externalId) || $externalId === '') {
            return;
        }

        try {
            /** @var SubscriptionEntity $sub */
            $sub = $this->dispatcher->dispatch(new ReadSubscriptionCommand($gateway, $externalId));
        } catch (SubscriptionNotFoundException) {
            return;
        }

        $this->recordFor($sub, $outcome);
    }

    /** @param self::PAID|self::FAILED $outcome */
    public function recordFor(SubscriptionEntity $sub, string $outcome): void
    {
        $this->dispatcher->dispatch(new RecordSubscriptionPaymentCommand($sub, match ($outcome) {
            self::PAID => SubscriptionPaymentOutcome::PAID,
            self::FAILED => SubscriptionPaymentOutcome::FAILED,
        }));
    }
}
