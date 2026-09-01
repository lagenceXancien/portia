<?php

declare(strict_types=1);

namespace Affiliate\Application\Listeners;

use Affiliate\Application\Commands\TrackAffiliateCommand;
use Affiliate\Domain\Exceptions\AffiliateNotFoundException;
use Billing\Domain\Events\SubscriptionUsageResetEvent;
use Billing\Infrastructure\Currency\ExchangeInterface;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\CommandBus\Dispatcher;

class TrackRecurringConversion
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ExchangeInterface $exchange,

        #[Inject('option.affiliates.is_enabled')]
        private bool $isEnabled = false,

        #[Inject('option.affiliates.commission')]
        private float $commission = 0,

        #[Inject('option.affiliates.is_recurring_commission')]
        private ?bool $isRecurringCommission = null,

        #[Inject('option.affiliates.commission_window_days')]
        private null|string|int $commissionWindowDays = null,
    ) {}

    public function __invoke(SubscriptionUsageResetEvent $event): void
    {
        if (!$this->isEnabled || !($this->isRecurringCommission ?? false)) {
            return;
        }

        $subscription = $event->subscription;
        $order = $subscription->getOrder();

        if (!$order) {
            return;
        }

        $plan = $subscription->getPlan();
        $price = $plan->getPrice();

        if ($price->value <= 0) {
            return;
        }

        $owner = $subscription->getWorkspace()->getOwner();
        $referredBy = $owner->getReferredBy();

        if (!$referredBy) {
            return;
        }

        $affiliate = $referredBy->getAffiliate();

        if (!$affiliate) {
            return;
        }

        $days = $this->commissionWindowDays;
        if ($days && $days > 0) {
            $signupDate = $owner->getCreatedAt();
            $cutoff = (new \DateTimeImmutable())->modify("-{$days} days");
            if ($signupDate < $cutoff) {
                return;
            }
        }

        $commissionRate = $this->commission / 100;
        $amount = $this->exchange->convert(
            $price,
            $order->getCurrencyCode(),
            'USD'
        );
        $amountValue = (int) ($amount->value * $commissionRate);

        $cmd = new TrackAffiliateCommand($affiliate->getCode(), 'conversion');
        $cmd->setAmount($amountValue);

        try {
            $this->dispatcher->dispatch($cmd);
        } catch (AffiliateNotFoundException) {
            // Do nothing if the affiliate is not found
        }
    }
}
