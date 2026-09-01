<?php

declare(strict_types=1);

namespace Affiliate\Application\Listeners;

use Affiliate\Application\Commands\TrackAffiliateCommand;
use Affiliate\Domain\Exceptions\AffiliateNotFoundException;
use Billing\Domain\Events\OrderFulfilledEvent;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\ValueObjects\OrderStatus;
use Billing\Infrastructure\Currency\ExchangeInterface;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\CommandBus\Dispatcher;

class TrackConversion
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ExchangeInterface $exchange,
        private OrderRepositoryInterface $orderRepository,

        #[Inject('option.affiliates.is_enabled')]
        private bool $isEnabled = false,

        #[Inject('option.affiliates.commission')]
        private float $commission = 0,

        #[Inject('option.affiliates.first_order_only')]
        private bool $firstOrderOnly = true,

        #[Inject('option.affiliates.commission_window_days')]
        private null|string|int $commissionWindowDays = null,
    ) {}

    public function __invoke(OrderFulfilledEvent $event): void
    {
        $order = $event->order;
        $subtotal = $order->getTotalPrice();

        if ($subtotal->value <= 0) {
            return;
        }

        if (!$this->isEnabled) {
            return;
        }

        $owner = $order->getWorkspace()->getOwner();
        $user = $owner->getReferredBy();

        if (!$user) {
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

        if ($this->firstOrderOnly) {
            $fulfilledCount = $this->orderRepository
                ->filterByWorkspace($order->getWorkspace())
                ->filterByStatus(OrderStatus::COMPLETED)
                ->count();

            if ($fulfilledCount > 1) {
                return;
            }
        }

        $affiliate = $user->getAffiliate();

        if ($affiliate) {
            $commissionRate = ($this->commission ?? 0) / 100;
            $amount = $this->exchange->convert($subtotal, $order->getCurrencyCode(), 'USD');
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
}
