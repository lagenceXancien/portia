<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Gateways\PayPal;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\ReadSubscriptionCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Infrastructure\Payments\PaymentModeSelector;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use Easy\Container\Attributes\Inject;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

class WebhookRequestHandler implements WebhookHandlerInterface
{
    private PayPalWebhookRequestValidator $validator;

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
                break;
        }
    }

    private function saveInvoice(object $resoource)
    {
    }

    private function cancelSubscription(object $resource)
    {
        $cmd = ReadSubscriptionCommand::createByExternalId(
            'paypal',
            $resource->id
        );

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
