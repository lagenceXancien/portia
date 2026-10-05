<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Gateways\Stripe;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\ReadSubscriptionCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Infrastructure\Payments\PaymentModeSelector;
use Billing\Infrastructure\Payments\SubscriptionPaymentRecorder;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Stripe\Event;
use Stripe\StripeObject;
use Stripe\Subscription;
use UnexpectedValueException;

class WebhookRequestHandler implements WebhookHandlerInterface
{
    private const MAX_PAYLOAD_BYTES = 1_048_576;

    /**
     * Invoice events that tell whether the subscription period is paid
     * (C2-30): a failed charge suspends the credit renewals, a paid invoice
     * resumes them.
     */
    private const INVOICE_OUTCOMES = [
        Event::INVOICE_PAID => SubscriptionPaymentRecorder::PAID,
        Event::INVOICE_PAYMENT_SUCCEEDED => SubscriptionPaymentRecorder::PAID,
        Event::INVOICE_PAYMENT_FAILED => SubscriptionPaymentRecorder::FAILED,
    ];

    /** Subscription statuses that tell whether the current period is paid (C2-30). */
    private const STATUS_OUTCOMES = [
        Subscription::STATUS_ACTIVE => SubscriptionPaymentRecorder::PAID,
        Subscription::STATUS_TRIALING => SubscriptionPaymentRecorder::PAID,
        Subscription::STATUS_PAST_DUE => SubscriptionPaymentRecorder::FAILED,
        Subscription::STATUS_UNPAID => SubscriptionPaymentRecorder::FAILED,
    ];

    private ?string $secret;

    private SubscriptionPaymentRecorder $payments;

    /**
     * @param Dispatcher $dispatcher
     * @param PaymentModeSelector $modeSelector
     * @param null|string $mode
     * @param null|string $testSecret
     * @param null|string $liveSecret
     * @return void
     */
    public function __construct(
        private Dispatcher $dispatcher,
        PaymentModeSelector $modeSelector,
        #[Inject('option.stripe.mode')]
        ?string $mode = 'test',
        #[Inject('option.stripe.test.webhook_secret')]
        ?string $testSecret = null,
        #[Inject('option.stripe.live.webhook_secret')]
        ?string $liveSecret = null,
    ) {
        $this->secret = $modeSelector->select(
            $mode,
            [
                'test' => $testSecret,
                'live' => $liveSecret,
            ],
            'test'
        );
        $this->payments = new SubscriptionPaymentRecorder($dispatcher);
    }

    public function handle(ServerRequestInterface $request): void
    {
        $payload = $this->validateRequest($request);

        $header = $request->getHeaderLine('Stripe-Signature');

        try {
            $event = \Stripe\Webhook::constructEvent(
                $payload,
                $header,
                $this->secret
            );
        } catch (UnexpectedValueException $e) {
            // Invalid payload
            throw new HttpException(
                $e->getMessage(),
                StatusCode::BAD_REQUEST
            );
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            // Invalid signature
            throw new HttpException(
                $e->getMessage(),
                StatusCode::BAD_REQUEST
            );
        }

        $type = $event->type;
        $object = $event->data->offsetGet('object');

        if (isset(self::INVOICE_OUTCOMES[$type])) {
            $reference = $object->offsetGet('subscription');
            $this->payments->record(
                'stripe',
                $reference instanceof StripeObject ? $reference->offsetGet('id') : $reference,
                self::INVOICE_OUTCOMES[$type]
            );
            return;
        }

        if (
            $type === Event::CUSTOMER_SUBSCRIPTION_UPDATED
            || $type === Event::CUSTOMER_SUBSCRIPTION_DELETED
        ) {
            $this->updateSubscription($object);
        }
    }

    /**
     * @param ServerRequestInterface $request
     * @return string
     * @throws HttpException
     */
    private function validateRequest(ServerRequestInterface $request): string
    {
        if (!$this->secret) {
            throw new HttpException(
                'Stripe webhook secret is not set',
                StatusCode::INTERNAL_SERVER_ERROR
            );
        }

        $header = $request->getHeaderLine('Stripe-Signature');

        if (!$header) {
            throw new HttpException(
                'Missing Stripe-Signature header',
                StatusCode::BAD_REQUEST
            );
        }

        $contentLength = $request->getHeaderLine('Content-Length');
        if (
            $contentLength !== ''
            && (
                !ctype_digit($contentLength)
                || (int) $contentLength > self::MAX_PAYLOAD_BYTES
            )
        ) {
            throw new HttpException(
                'Stripe webhook payload is too large',
                StatusCode::PAYLOAD_TOO_LARGE,
            );
        }

        return $this->readBoundedPayload($request);
    }

    private function readBoundedPayload(
        ServerRequestInterface $request
    ): string {
        $stream = $request->getBody();
        if (!$stream->isReadable()) {
            throw new HttpException(
                'Stripe webhook payload is unreadable',
                StatusCode::BAD_REQUEST,
            );
        }

        $payload = '';
        while (!$stream->eof()) {
            $remaining = self::MAX_PAYLOAD_BYTES + 1 - strlen($payload);
            if ($remaining <= 0) {
                throw new HttpException(
                    'Stripe webhook payload is too large',
                    StatusCode::PAYLOAD_TOO_LARGE,
                );
            }

            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '') {
                throw new HttpException(
                    'Stripe webhook payload is unreadable',
                    StatusCode::BAD_REQUEST,
                );
            }
            $payload .= $chunk;
        }

        if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            throw new HttpException(
                'Stripe webhook payload is too large',
                StatusCode::PAYLOAD_TOO_LARGE,
            );
        }

        return $payload;
    }

    /**
     * @param Subscription $object
     * @return void
     * @throws NoHandlerFoundException
     */
    private function updateSubscription(Subscription $object)
    {
        $cmd = new ReadSubscriptionCommand('stripe', $object->id);

        try {
            $sub = $this->readSubscription($cmd);
        } catch (SubscriptionNotFoundException $th) {
            return;
        }

        if (
            in_array($object->status, [
            Subscription::STATUS_CANCELED,
            Subscription::STATUS_INCOMPLETE_EXPIRED
            ])
        ) {
            $this->cancelSubscription($sub);
            return;
        }

        if (isset(self::STATUS_OUTCOMES[$object->status])) {
            $this->payments->recordFor($sub, self::STATUS_OUTCOMES[$object->status]);
        }
    }

    /**
     * @param SubscriptionEntity $sub
     * @return void
     * @throws NoHandlerFoundException
     */
    private function cancelSubscription(SubscriptionEntity $sub)
    {
        try {
            $cmd = new CancelSubscriptionCommand($sub);
            $this->dispatcher->dispatch($cmd);
        } catch (PlanNotFoundException $th) {
            //throw $th;
        }
    }

    /**
     * @throws SubscriptionNotFoundException
     * @throws NoHandlerFoundException
     */
    private function readSubscription(
        ReadSubscriptionCommand $command
    ): SubscriptionEntity {
        /** @var SubscriptionEntity $subscription */
        $subscription = $this->dispatcher->dispatch($command);

        return $subscription;
    }
}
