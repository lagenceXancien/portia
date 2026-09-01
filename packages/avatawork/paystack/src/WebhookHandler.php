<?php

declare(strict_types=1);

namespace Avatawork\Paystack;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Billing\Application\Commands\ReadSubscriptionCommand;
use Billing\Domain\Exceptions\SubscriptionNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\WebhookException;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use Easy\Container\Attributes\Inject;
use JsonException;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;

/**
 * Class WebhookHandler
 *
 * This class implements the WebhookHandlerInterface and is responsible for
 * handling Paystack webhooks.
 */
class WebhookHandler implements WebhookHandlerInterface
{
    private const MAX_PAYLOAD_BYTES = 1_048_576;

    /**
     * WebhookHandler constructor.
     *
     * @param Dispatcher $dispatcher The event dispatcher.
     * @param string|null $secret The Paystack secret key.
     */
    public function __construct(
        private Dispatcher $dispatcher,
        #[Inject('option.paystack.secret_key')]
        private ?string $secret = null,
        #[Inject('option.paystack.mode')]
        private string $mode = 'test',
        #[Inject('option.paystack.test.secret_key')]
        private ?string $testSecret = null,
        #[Inject('option.paystack.live.secret_key')]
        private ?string $liveSecret = null,
    ) {
    }

    /**
     * @inheritDoc
     * @throws RuntimeException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): void
    {
        $payload = $this->validateRequest($request);

        $event = $payload->event;
        $data = $payload->data;

        switch ($event) {
            case 'invoice.create':
            case 'invoice.update':
            case 'invoice.payment_failed':
                $this->saveInvoice($data);
                break;

            case 'subscription.not_renew':
            case 'subscription.disable':
                $this->cancelSubscription($data);
                break;
        }
    }

    /**
     * Validate the Paystack webhook request.
     *
     * @param ServerRequestInterface $request The incoming webhook request.
     * @return object The decoded payload of the webhook request.
     * @throws WebhookException If the webhook request is invalid or the
     * signature cannot be verified.
     * @throws RuntimeException If the secret key is not set.
     */
    private function validateRequest(ServerRequestInterface $request): object
    {
        $secret = $this->getSecret();
        if ($secret === null) {
            throw new RuntimeException('Paystack webhook is not configured');
        }

        $header = $request->getHeaderLine('X-Paystack-Signature');

        if (preg_match('/\A[0-9a-fA-F]{128}\z/D', $header) !== 1) {
            throw new WebhookException('Missing X-Paystack-Signature header');
        }

        $contentLength = $request->getHeaderLine('Content-Length');
        if (
            $contentLength !== ''
            && (
                !ctype_digit($contentLength)
                || (int) $contentLength > self::MAX_PAYLOAD_BYTES
            )
        ) {
            throw new WebhookException('Paystack webhook payload is too large');
        }

        $payload = $this->readBoundedPayload($request);
        $hash = hash_hmac('sha512', $payload, $secret);

        if (!hash_equals($hash, strtolower($header))) {
            throw new WebhookException(
                'Unable to verify Paystack webhook signature'
            );
        }

        try {
            $decoded = json_decode($payload, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new WebhookException(
                'Invalid Paystack webhook payload',
                previous: $exception,
            );
        }

        if (
            !is_object($decoded)
            || !is_string($decoded->event ?? null)
            || strlen($decoded->event) > 100
            || !is_object($decoded->data ?? null)
        ) {
            throw new WebhookException('Invalid Paystack webhook payload');
        }

        return $decoded;
    }

    private function getSecret(): ?string
    {
        $secret = $this->mode === 'live'
            ? $this->liveSecret
            : $this->testSecret;

        $secret = trim((string) ($secret ?: $this->secret));

        return $secret === '' ? null : $secret;
    }

    private function readBoundedPayload(ServerRequestInterface $request): string
    {
        $stream = $request->getBody();
        if (!$stream->isReadable()) {
            throw new WebhookException('Paystack webhook payload is unreadable');
        }

        $payload = '';
        while (!$stream->eof()) {
            $remaining = self::MAX_PAYLOAD_BYTES + 1 - strlen($payload);
            if ($remaining <= 0) {
                throw new WebhookException(
                    'Paystack webhook payload is too large'
                );
            }

            $chunk = $stream->read(min(8192, $remaining));
            if ($chunk === '' && !$stream->eof()) {
                throw new WebhookException(
                    'Paystack webhook payload is unreadable'
                );
            }

            $payload .= $chunk;
        }

        if (strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            throw new WebhookException('Paystack webhook payload is too large');
        }

        return $payload;
    }

    /**
     * Save the invoice.
     *
     * @param object $invoice The invoice data.
     */
    private function saveInvoice(object $invoice): void
    {
        // Save the invoice...
    }

    /**
     * Cancel the subscription.
     *
     * @param object $object The subscription data.
     * @return void
     * @throws NoHandlerFoundException If the command handler is not found.
     */
    private function cancelSubscription(object $object): void
    {
        $subscriptionCode = $object->subscription_code ?? null;
        if (
            !is_string($subscriptionCode)
            || preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $subscriptionCode)
            !== 1
        ) {
            throw new WebhookException('Invalid Paystack subscription event');
        }

        $cmd = ReadSubscriptionCommand::createByExternalId(
            Paystack::LOOKUP_KEY,
            $subscriptionCode
        );

        try {
            $sub = $this->dispatcher->dispatch($cmd);
        } catch (SubscriptionNotFoundException $th) {
            return;
        }

        $cmd = new CancelSubscriptionCommand($sub);
        $this->dispatcher->dispatch($cmd);
    }
}
