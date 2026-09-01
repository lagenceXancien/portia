<?php

declare(strict_types=1);

namespace Avatawork\Paystack;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Helper;
use Billing\Infrastructure\Payments\OffsitePaymentGatewayInterface;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Psr\Http\Message\UriInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use JsonException;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\UriFactoryInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\CurrencyCode;
use User\Domain\Entities\UserEntity;

class Paystack implements OffsitePaymentGatewayInterface
{
    public const LOOKUP_KEY = 'paystack';

    public function __construct(
        private Client $client,
        private Helper $helper,
        private UriFactoryInterface $factory,
        private TransactionVerifier $transactionVerifier,
        #[Inject('option.paystack.is_enabled')]
        private bool $isEnabled = false,
        #[Inject('option.paystack.currency')]
        private ?string $currency = null,
    ) {
    }

    #[Override]
    public function getLogo(): string
    {
        return file_get_contents(__DIR__ . '/logo.svg');
    }

    #[Override]
    public function getButtonBackgroundColor(): string
    {
        return '#011B33';
    }

    #[Override]
    public function getButtonTextColor(): string
    {
        return '#ffffff';
    }

    #[Override]
    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    #[Override]
    public function getName(): string
    {
        return 'Paystack';
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     * @throws RuntimeException
     */
    #[Override]
    public function purchase(OrderEntity $order): UriInterface
    {
        $customer = $this->findOrCreateCustomer($order->getWorkspace()->getOwner());
        [$amount, $currency] = $this->getCharge($order);

        $body = [
            'amount' => $this->toGatewayAmount($amount, $currency),
            'email' => $customer->email,
            'currency' => $currency->value,
            'callback_url' => $this->helper->generateReturnUrl(
                $order,
                self::LOOKUP_KEY
            ),
            'metadata' => [
                'order_id' => (string) $order->getId()->getValue(),
                'plan_snapshot_id' => (string) $order->getPlan()
                    ->getId()
                    ->getValue(),
                "cancel_action" => $this->helper->generateCancelUrl(
                    $order,
                    self::LOOKUP_KEY
                )
            ],
        ];

        if ($order->getPlan()->getBillingCycle()->isRecurring()) {
            $plan = $this->findOrCreatePlan($order);
            $trial_days = $order->getTrialPeriodDays()->value;

            if ($trial_days && $trial_days > 0) {
                // Subscription creation will be handled in completePurchase
                $body['amount'] = $this->getMinimumAmount($currency);
                $body['metadata']['plan_code'] = $plan->plan_code;
            } else {
                $body['plan'] = $plan->plan_code;
                $body['metadata']['plan_code'] = $plan->plan_code;
            }

            $body['metadata']['custom_filters'] = [
                'recurring' => true
            ];
        }

        $resp = $this->client->sendRequest(
            'POST',
            '/transaction/initialize',
            $body
        );

        $contents = $this->decodeResponse($resp->getBody()->getContents());

        if (($contents->status ?? null) !== true) {
            throw new PaymentException(
                $contents->message ?? 'Failed to initialize transaction'
            );
        }

        $transaction = $contents->data ?? null;
        if (
            !is_object($transaction)
            || !isset($transaction->authorization_url)
            || !is_string($transaction->authorization_url)
        ) {
            throw new PaymentException('Failed to initialize transaction');
        }

        return $this->factory->createUri($transaction->authorization_url);
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     * @throws RuntimeException
     */
    #[Override]
    public function completePurchase(
        OrderEntity $order,
        array $params = []
    ): string {
        $reference = $this->transactionVerifier->validateReference(
            $params['trxref'] ?? null,
        );

        // Read subscription
        $resp = $this->client->sendRequest(
            'GET',
            '/transaction/verify/' . rawurlencode($reference)
        );

        $contents = $this->decodeResponse($resp->getBody()->getContents());
        if (($contents->status ?? null) !== true) {
            throw new PaymentException(
                $contents->message ?? 'Failed to verify transaction'
            );
        }

        [$amount, $currency] = $this->getCharge($order);
        $expectedAmount = $this->toGatewayAmount($amount, $currency);
        if (
            $order->getPlan()->getBillingCycle()->isRecurring()
            && $order->getTrialPeriodDays()->value > 0
        ) {
            $expectedAmount = $this->getMinimumAmount($currency);
        }

        $transaction = $this->transactionVerifier->verify(
            $contents->data ?? null,
            $reference,
            (string) $order->getId()->getValue(),
            (string) $order->getPlan()->getId()->getValue(),
            $expectedAmount,
            $currency->value,
            $order->getWorkspace()->getOwner()->getEmail()->value,
        );

        if (!$order->getPlan()->getBillingCycle()->isRecurring()) {
            return (string) $transaction->id;
        }

        $trial_days = $order->getTrialPeriodDays()->value;
        if (!$trial_days || $trial_days < 1) {
            // Subscription is already created by Paystack on purchase
            $resp = $this->client->sendRequest(
                'GET',
                "/subscription",
                params: [
                    'customer' => $transaction->customer->id,
                    'plan' => $transaction->plan_object->id,
                ]
            );

            $contents = $this->decodeResponse($resp->getBody()->getContents());

            if (($contents->status ?? null) !== true || empty($contents->data)) {
                throw new PaymentException(
                    $contents->message ?? 'Failed to verify subscription'
                );
            }

            $subscription = $contents->data[0];
            return $subscription->subscription_code;
        }


        return $this->completeTrialSubscription(
            $order,
            $transaction,
            $trial_days,
        );
    }

    private function completeTrialSubscription(
        OrderEntity $order,
        object $transaction,
        int $trialDays,
    ): string {
        $context = $this->trialContext($order, $transaction, $trialDays);
        $subscription = $this->findTrialSubscription($context);
        $this->ensureTrialRefund($context);

        return $subscription ?? $this->createTrialSubscription($context);
    }

    /**
     * @return array{
     *   transaction_id:string,
     *   customer_id:string,
     *   plan_code:string,
     *   authorization_code:string,
     *   start_timestamp:int,
     *   start_date:string,
     *   amount:int,
     *   currency:string,
     *   refund_amount:int
     * }
     */
    private function trialContext(
        OrderEntity $order,
        object $transaction,
        int $trialDays,
    ): array {
        $customer = $transaction->customer ?? null;
        $metadata = $transaction->metadata ?? null;
        $authorization = $transaction->authorization ?? null;
        $refundAmount = $transaction->amount ?? null;
        if (
            !is_object($customer)
            || !is_object($metadata)
            || !is_object($authorization)
            || !is_int($refundAmount)
        ) {
            throw new PaymentException('Invalid Paystack trial proof');
        }

        $start = DateTimeImmutable::createFromInterface($order->getCreatedAt())
            ->modify('+' . $trialDays . ' days');
        [$amount, $currency] = $this->getCharge($order);

        return [
            'transaction_id' => $this->providerId(
                $transaction->id ?? null,
                'transaction'
            ),
            'customer_id' => $this->providerId(
                $customer->id ?? null,
                'customer'
            ),
            'plan_code' => $this->providerCode(
                $metadata->plan_code ?? null,
                'PLN_',
                'plan'
            ),
            'authorization_code' => $this->providerCode(
                $authorization->authorization_code ?? null,
                'AUTH_',
                'authorization'
            ),
            'start_timestamp' => $start->getTimestamp(),
            'start_date' => $start->format(DateTimeInterface::ATOM),
            'amount' => $this->toGatewayAmount($amount, $currency),
            'currency' => $currency->value,
            'refund_amount' => $refundAmount,
        ];
    }

    /**
     * @param array{
     *   transaction_id:string,
     *   customer_id:string,
     *   plan_code:string,
     *   authorization_code:string,
     *   start_timestamp:int,
     *   start_date:string,
     *   amount:int,
     *   currency:string,
     *   refund_amount:int
     * } $context
     */
    private function findTrialSubscription(array $context): ?string
    {
        $response = $this->client->sendRequest(
            'GET',
            '/subscription',
            params: [
                'customer' => $context['customer_id'],
                'perPage' => 100,
            ]
        );
        $contents = $this->decodeResponse(
            $response->getBody()->getContents()
        );
        $subscriptions = $contents->data ?? null;
        if (($contents->status ?? null) !== true || !is_array($subscriptions)) {
            throw new PaymentException('Failed to reconcile trial subscription');
        }

        $matches = [];
        foreach ($subscriptions as $subscription) {
            if (!is_object($subscription)) {
                throw new PaymentException('Invalid Paystack subscription list');
            }
            if (!$this->matchesTrialSubscription($subscription, $context)) {
                continue;
            }

            $status = strtolower((string) ($subscription->status ?? ''));
            if (!in_array($status, ['active', 'attention'], true)) {
                throw new PaymentException(
                    'Paystack trial subscription requires manual reconciliation'
                );
            }
            $code = $this->providerCode(
                $subscription->subscription_code ?? null,
                'SUB_',
                'subscription'
            );
            $matches[$code] = true;
        }

        if (count($matches) > 1) {
            throw new PaymentException('Ambiguous Paystack trial subscription');
        }

        return array_key_first($matches);
    }

    /**
     * @param array{
     *   transaction_id:string,
     *   customer_id:string,
     *   plan_code:string,
     *   authorization_code:string,
     *   start_timestamp:int,
     *   start_date:string,
     *   amount:int,
     *   currency:string,
     *   refund_amount:int
     * } $context
     */
    private function matchesTrialSubscription(
        object $subscription,
        array $context,
    ): bool {
        $fields = $this->trialSubscriptionFields($subscription);
        if ($fields === null) {
            return false;
        }

        return $this->sameProviderId(
            $fields['customer_id'],
            $context['customer_id']
        )
            && hash_equals(
                $context['authorization_code'],
                $fields['authorization_code']
            )
            && hash_equals($context['plan_code'], $fields['plan_code'])
            && (int) $fields['start'] === $context['start_timestamp']
            && $fields['amount'] === $context['amount']
            && $fields['currency'] === $context['currency'];
    }

    /**
     * @return array{
     *   customer_id:mixed,
     *   authorization_code:string,
     *   plan_code:string,
     *   start:int|string,
     *   amount:int,
     *   currency:mixed
     * }|null
     */
    private function trialSubscriptionFields(object $subscription): ?array
    {
        $customer = $subscription->customer ?? null;
        $plan = $subscription->plan ?? null;
        $authorization = $subscription->authorization ?? null;
        $start = $subscription->start ?? null;
        $amount = $subscription->amount ?? null;
        if (!is_object($plan)) {
            return null;
        }
        if (!is_object($authorization)) {
            return null;
        }
        $authorizationCode = $authorization->authorization_code ?? null;
        if (!is_string($authorizationCode)) {
            return null;
        }
        $planCode = $plan->plan_code ?? null;
        if (!is_string($planCode)) {
            return null;
        }
        if (!is_int($start) && !is_string($start)) {
            return null;
        }
        if (!is_int($amount)) {
            return null;
        }

        return [
            'customer_id' => is_object($customer)
                ? ($customer->id ?? null)
                : $customer,
            'authorization_code' => $authorizationCode,
            'plan_code' => $planCode,
            'start' => $start,
            'amount' => $amount,
            'currency' => $plan->currency ?? null,
        ];
    }

    /**
     * @param array{
     *   transaction_id:string,
     *   customer_id:string,
     *   plan_code:string,
     *   authorization_code:string,
     *   start_timestamp:int,
     *   start_date:string,
     *   amount:int,
     *   currency:string,
     *   refund_amount:int
     * } $context
     */
    private function ensureTrialRefund(array $context): void
    {
        $response = $this->client->sendRequest(
            'GET',
            '/refund',
            params: [
                'transaction' => $context['transaction_id'],
                'perPage' => 100,
            ]
        );
        $contents = $this->decodeResponse(
            $response->getBody()->getContents()
        );
        $refunds = $contents->data ?? null;
        if (($contents->status ?? null) !== true || !is_array($refunds)) {
            throw new PaymentException('Failed to reconcile trial refund');
        }

        foreach ($refunds as $refund) {
            if (!is_object($refund)) {
                throw new PaymentException('Invalid Paystack refund list');
            }
            if (
                !$this->sameProviderId(
                    $this->refundTransactionId($refund),
                    $context['transaction_id']
                )
            ) {
                continue;
            }
            if (!$this->matchesTrialRefund($refund, $context)) {
                throw new PaymentException(
                    'Paystack trial refund requires manual reconciliation'
                );
            }
            return;
        }

        $response = $this->client->sendRequest(
            'POST',
            '/refund',
            [
                'transaction' => $context['transaction_id'],
                'customer_note' => 'Refund for trialing. Will be charged again in full amount after trial.',
                'merchant_note' => 'Refund for trialing. Will be charged again in full amount after trial.',
            ]
        );
        $contents = $this->decodeResponse(
            $response->getBody()->getContents()
        );
        if (($contents->status ?? null) !== true) {
            throw new PaymentException(
                $contents->message ?? 'Failed to refund transaction'
            );
        }
    }

    private function refundTransactionId(object $refund): mixed
    {
        $transaction = $refund->transaction ?? null;

        return is_object($transaction)
            ? ($transaction->id ?? null)
            : $transaction;
    }

    /**
     * @param array{refund_amount:int,currency:string} $context
     */
    private function matchesTrialRefund(object $refund, array $context): bool
    {
        $status = strtolower((string) ($refund->status ?? ''));

        return ($refund->amount ?? null) === $context['refund_amount']
            && ($refund->currency ?? null) === $context['currency']
            && in_array(
                $status,
                ['pending', 'processing', 'processed', 'needs-attention'],
                true
            );
    }

    /**
     * @param array{
     *   transaction_id:string,
     *   customer_id:string,
     *   plan_code:string,
     *   authorization_code:string,
     *   start_timestamp:int,
     *   start_date:string,
     *   amount:int,
     *   currency:string,
     *   refund_amount:int
     * } $context
     */
    private function createTrialSubscription(array $context): string
    {
        $response = $this->client->sendRequest(
            'POST',
            '/subscription',
            [
                'customer' => $context['customer_id'],
                'plan' => $context['plan_code'],
                'authorization' => $context['authorization_code'],
                'start_date' => $context['start_date'],
            ]
        );
        $contents = $this->decodeResponse(
            $response->getBody()->getContents()
        );
        if (($contents->status ?? null) === true) {
            return $this->subscriptionCode($contents->data ?? null);
        }

        $reconciled = $this->findTrialSubscription($context);
        if ($reconciled !== null) {
            return $reconciled;
        }
        throw new PaymentException(
            $contents->message ?? 'Failed to create subscription'
        );
    }

    private function subscriptionCode(mixed $subscription): string
    {
        if (!is_object($subscription)) {
            throw new PaymentException('Invalid Paystack subscription response');
        }

        return $this->providerCode(
            $subscription->subscription_code ?? null,
            'SUB_',
            'subscription'
        );
    }

    private function providerId(mixed $value, string $label): string
    {
        if (
            (is_int($value) && $value > 0)
            || (
                is_string($value)
                && strlen($value) <= 20
                && preg_match('/\A[1-9][0-9]*\z/D', $value) === 1
            )
        ) {
            return (string) $value;
        }

        throw new PaymentException('Invalid Paystack ' . $label . ' id');
    }

    private function sameProviderId(mixed $value, string $expected): bool
    {
        try {
            return hash_equals($expected, $this->providerId($value, 'entity'));
        } catch (PaymentException) {
            return false;
        }
    }

    private function providerCode(
        mixed $value,
        string $prefix,
        string $label,
    ): string {
        if (
            !is_string($value)
            || strlen($value) > 100
            || preg_match(
                '/\A' . preg_quote($prefix, '/') . '[A-Za-z0-9]+\z/D',
                $value
            ) !== 1
        ) {
            throw new PaymentException('Invalid Paystack ' . $label . ' code');
        }

        return $value;
    }

    /**
     * @inheritDoc
     * @throws InvalidArgumentException
     * @throws ClientExceptionInterface
     * @throws RuntimeException
     */
    #[Override]
    public function cancelSubscription(string $subscriptionId): void
    {
        $subscriptionId = $this->providerCode(
            $subscriptionId,
            'SUB_',
            'subscription'
        );
        $resp = $this->client->sendRequest(
            'GET',
            '/subscription/' . rawurlencode($subscriptionId)
        );

        $contents = $this->decodeResponse($resp->getBody()->getContents());

        if (($contents->status ?? null) !== true) {
            throw new PaymentException(
                $contents->message ?? 'Failed to find subscription'
            );
        }

        $subscription = $contents->data;
        if (!is_object($subscription)) {
            throw new PaymentException('Invalid Paystack subscription response');
        }
        $subscriptionCode = $this->providerCode(
            $subscription->subscription_code ?? null,
            'SUB_',
            'subscription'
        );
        if (!hash_equals($subscriptionId, $subscriptionCode)) {
            throw new PaymentException('Paystack subscription does not match');
        }
        $status = strtolower((string) ($subscription->status ?? ''));
        if (
            in_array(
                $status,
                ['non-renewing', 'completed', 'complete', 'cancelled'],
                true
            )
        ) {
            return;
        }
        if (!in_array($status, ['active', 'attention'], true)) {
            throw new PaymentException('Invalid Paystack subscription status');
        }
        $emailToken = $this->providerCode(
            $subscription->email_token ?? null,
            '',
            'email token'
        );

        $resp = $this->client->sendRequest(
            'POST',
            '/subscription/disable',
            [
                'code' => $subscriptionId,
                'token' => $emailToken,
            ]
        );

        $contents = $this->decodeResponse($resp->getBody()->getContents());
        if (($contents->status ?? null) !== true) {
            throw new PaymentException(
                $contents->message ?? 'Failed to cancel subscription'
            );
        }
    }

    #[Override]
    public function getWebhookHandler(): string|WebhookHandlerInterface
    {
        return WebhookHandler::class;
    }

    /**
     * Finds or creates a plan based on the given snapshot and currency code.
     *
     * @param OrderEntity $order The order entity containing plan details.
     * @return object The found or created plan object.
     * @throws PaymentException If there is an error creating the plan.
     */
    private function findOrCreatePlan(
        OrderEntity $order
    ): object {
        $snapshot = $order->getPlan();
        $coupon = $order->getCoupon();
        [$amount, $currency] = $this->getCharge($order);
        $gatewayAmount = $this->toGatewayAmount($amount, $currency);

        $page = 1;
        while (true) {
            $resp = $this->client->sendRequest(
                'GET',
                "/plan",
                params: [
                    'page' => $page,
                    'perPage' => 50,
                ]
            );

            if ($resp->getStatusCode() != 200) {
                break;
            }

            $list = $this->decodeResponse($resp->getBody()->getContents());
            if (!is_array($list->data ?? null)) {
                throw new PaymentException('Failed to list Paystack plans');
            }

            foreach ($list->data as $plan) {
                if ($plan->is_deleted) {
                    continue;
                }

                $key = (string) $snapshot->getId()->getValue();
                if ($coupon) {
                    $key .= ' / ' . (string) $coupon->getId()->getValue();
                }

                if ($plan->description !== $key) {
                    continue;
                }

                if (
                    ($plan->amount ?? null) !== $gatewayAmount
                    || ($plan->currency ?? null) !== $currency->value
                ) {
                    continue;
                }

                return $plan;
            }

            $hasMore = $list->meta->pageCount > $list->meta->page;

            if (!empty($hasMore)) {
                $page++;
                continue;
            }

            break;
        }

        $body = [
            'name' => $snapshot->getTitle()->value
                . ' / ' . ucfirst($snapshot->getBillingCycle()->value),
            'amount' => $gatewayAmount,
            'interval' => $snapshot->getBillingCycle() == BillingCycle::YEARLY
                ? 'annually' : 'monthly',
            'currency' => $currency->value,
            'description' => (string) $snapshot->getId()->getValue()
        ];

        if ($coupon) {
            $body['name'] .= ' / ' . $coupon->getCode()->value;
            $body['description'] .= ' / ' . (string)$coupon->getId()->getValue();
        }

        $resp = $this->client->sendRequest('POST', '/plan', $body);
        $contents = $this->decodeResponse($resp->getBody()->getContents());

        if (($contents->status ?? null) !== true) {
            throw new PaymentException(
                (string) ($contents->message ?? 'Failed to create plan')
            );
        }

        return $contents->data;
    }

    /**
     * Finds or creates a customer based on the provided user entity.
     *
     * @param UserEntity $user The user entity. Workspace owner.
     * @return object The customer object.
     * @throws PaymentException If there is an error creating the customer.
     */
    private function findOrCreateCustomer(UserEntity $user): object
    {
        $page = 1;
        while (true) {
            $resp = $this->client->sendRequest(
                'GET',
                "/customer",
                params: [
                    'page' => $page,
                    'perPage' => 50,
                ]
            );

            if ($resp->getStatusCode() != 200) {
                break;
            }

            $list = $this->decodeResponse($resp->getBody()->getContents());
            if (!is_array($list->data ?? null)) {
                throw new PaymentException('Failed to list Paystack customers');
            }

            foreach ($list->data as $customer) {
                if (
                    isset($customer->metadata->user_id)
                    && $customer->metadata->user_id ===
                    (string) $user->getId()->getValue()
                ) {
                    return $customer;
                }
            }

            $hasMore = $list->meta->pageCount > $list->meta->page;

            if (!empty($hasMore)) {
                $page++;
                continue;
            }

            break;
        }

        $body = [
            'email' => $user->getEmail()->value,
            'first_name' => $user->getFirstName()->value,
            'last_name' => $user->getLastName()->value,
            'metadata' => [
                'user_id' => (string) $user->getId()->getValue(),
            ],
        ];

        $resp = $this->client->sendRequest('POST', '/customer', $body);
        $contents = $this->decodeResponse($resp->getBody()->getContents());

        if (($contents->status ?? null) !== true) {
            throw new PaymentException(
                $contents->message ?? 'Failed to create customer'
            );
        }

        return $contents->data;
    }

    /**
     * Returns the minimum amount to charge based on the given currency.
     *
     * @param CurrencyCode $currency The currency code.
     * @return int The minimum amount.
     */
    private function getMinimumAmount(CurrencyCode $currency): int
    {
        return match ($currency->value) {
            'NGN' => 5000,
            'GHS' => 1,
            'ZAR' => 100,
            'USD' => 20,
            default => 100, // Other currencies not supported
        };
    }

    /**
     * Paystack expects amounts in gateway subunits.
     *
     * Most supported currencies already align with ISO fraction digits,
     * but XOF is treated as a 2-decimal gateway currency even though
     * ISO 4217 defines it as 0-decimal.
     */
    private function toGatewayAmount(Price $amount, CurrencyCode $currency): int
    {
        return match ($currency->value) {
            'XOF' => $amount->value * 100,
            default => $amount->value,
        };
    }

    /** @return array{0:Price,1:CurrencyCode} */
    private function getCharge(OrderEntity $order): array
    {
        return $this->helper->convert(
            $order->getTotalPrice(true),
            $order->getCurrencyCode(),
            $this->currency
        );
    }

    private function decodeResponse(string $payload): object
    {
        try {
            $decoded = json_decode($payload, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new PaymentException(
                'Invalid response from payment provider',
                previous: $exception,
            );
        }

        if (!is_object($decoded)) {
            throw new PaymentException('Invalid response from payment provider');
        }

        return $decoded;
    }
}
