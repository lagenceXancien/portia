<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Gateways\PayPal;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\ReadSubscriptionCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Infrastructure\Payments\PaymentModeSelector;
use Billing\Infrastructure\Payments\SubscriptionPaymentRecorder;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

class WebhookRequestHandler implements WebhookHandlerInterface
{
    /**
     * Subscription events that tell whether the current period is paid
     * (C2-30): a failed or suspended subscription earns no credits until
     * PayPal reports it active again.
     */
    private const SUBSCRIPTION_OUTCOMES = [
        'BILLING.SUBSCRIPTION.ACTIVATED' => SubscriptionPaymentRecorder::PAID,
        'BILLING.SUBSCRIPTION.RE-ACTIVATED' => SubscriptionPaymentRecorder::PAID,
        'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => SubscriptionPaymentRecorder::FAILED,
        'BILLING.SUBSCRIPTION.SUSPENDED' => SubscriptionPaymentRecorder::FAILED,
    ];

    private PayPalWebhookRequestValidator $validator;

    private SubscriptionPaymentRecorder $payments;

    public function __construct(
        private Dispatcher $dispatcher,
        Client $client,
        PaymentModeSelector $modeSelector,
        #[Inject('option.paypal.is_enabled')]
        bool $isEnabled = false,
        #[Inject('option.paypal.mode')]
        ?string $mode = 'sandbox',
        #[Inject('option.paypal.sandbox.webhook_id')]
        ?string $sandboxWebhookId = null,
        #[Inject('option.paypal.live.webhook_id')]
        ?string $liveWebhookId = null,
    ) {
        $webhookId = $modeSelector->select(
            $mode,
            [
                'sandbox' => $sandboxWebhookId,
                'live' => $liveWebhookId,
            ],
            'sandbox'
        );
        $errorMessage = $isEnabled ? null : 'PayPal is not enabled';
        $this->validator = new PayPalWebhookRequestValidator(
            $client,
            $webhookId,
            $errorMessage,
        );
        $this->payments = new SubscriptionPaymentRecorder($dispatcher);
    }

    public function handle(ServerRequestInterface $request): void
    {
        $event = $this->validator->validate($request);

        $resource = $event->resource;
        $type = $event->event_type;

        switch ($type) {
            case 'INVOICING.INVOICE.CANCELLED':
            case 'INVOICING.INVOICE.CREATED':
            case 'INVOICING.INVOICE.PAID':
            case 'INVOICING.INVOICE.REFUNDED':
            case 'INVOICING.INVOICE.SCHEDULED':
            case 'INVOICING.INVOICE.UPDATED':
                $this->saveInvoice($resource);
                break;

            case 'BILLING.SUBSCRIPTION.CANCELLED':
                $this->cancelSubscription($resource);
                break;

            default:
                $this->recordPayment($type, $resource);
                break;
        }
    }

    private function saveInvoice(object $resoource)
    {
    }

    /** The events that say whether a subscription charge was paid (C2-30). */
    private function recordPayment(string $type, object $resource): void
    {
        if ($type === 'PAYMENT.SALE.COMPLETED') {
            // A recurring charge: the sale carries the subscription id.
            $this->payments->record(
                'paypal',
                $resource->billing_agreement_id ?? null,
                SubscriptionPaymentRecorder::PAID
            );
            return;
        }

        if (isset(self::SUBSCRIPTION_OUTCOMES[$type])) {
            $this->payments->record('paypal', $resource->id ?? null, self::SUBSCRIPTION_OUTCOMES[$type]);
        }
    }

    private function cancelSubscription(object $resource)
    {
        $cmd = new ReadSubscriptionCommand('paypal', (string) ($resource->id ?? ''));

        try {
            $sub = $this->readSubscription($cmd);
        } catch (SubscriptionNotFoundException $th) {
            return;
        }

        try {
            $cmd = new CancelSubscriptionCommand($sub);
            $this->dispatcher->dispatch($cmd);
        } catch (PlanNotFoundException $th) {
            //throw $th;
        }
    }

    /** @throws SubscriptionNotFoundException */
    private function readSubscription(
        ReadSubscriptionCommand $command
    ): SubscriptionEntity {
        /** @var SubscriptionEntity $subscription */
        $subscription = $this->dispatcher->dispatch($command);

        return $subscription;
    }
}
