<?php

declare(strict_types=1);

namespace Avatawork\Paystack;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;

/**
 * Validates the immutable facts returned by Paystack before fulfillment.
 */
final class TransactionVerifier
{
    public function validateReference(mixed $reference): string
    {
        if (
            !is_string($reference)
            || preg_match('/\A[A-Za-z0-9.=-]{1,100}\z/D', $reference) !== 1
        ) {
            throw new PaymentException('Invalid Paystack transaction reference');
        }

        return $reference;
    }

    public function verify(
        mixed $transaction,
        string $expectedReference,
        string $expectedOrderId,
        string $expectedPlanSnapshotId,
        int $expectedAmount,
        string $expectedCurrency,
        string $expectedCustomerEmail,
    ): object {
        if (!is_object($transaction)) {
            $this->reject();
        }

        if (($transaction->status ?? null) !== 'success') {
            $this->reject();
        }

        $reference = $transaction->reference ?? null;
        if (
            !is_string($reference)
            || !hash_equals($expectedReference, $reference)
        ) {
            $this->reject();
        }

        if (
            !is_int($transaction->amount ?? null)
            || $transaction->amount !== $expectedAmount
        ) {
            $this->reject();
        }

        if (($transaction->currency ?? null) !== $expectedCurrency) {
            $this->reject();
        }

        $metadata = $transaction->metadata ?? null;
        if (!is_object($metadata)) {
            $this->reject();
        }

        if (($metadata->order_id ?? null) !== $expectedOrderId) {
            $this->reject();
        }

        if (
            ($metadata->plan_snapshot_id ?? null)
            !== $expectedPlanSnapshotId
        ) {
            $this->reject();
        }

        $customer = $transaction->customer ?? null;
        $email = is_object($customer) ? ($customer->email ?? null) : null;
        if (
            !is_string($email)
            || strcasecmp($email, $expectedCustomerEmail) !== 0
        ) {
            $this->reject();
        }

        $id = $transaction->id ?? null;
        if (!$this->isValidTransactionId($id)) {
            $this->reject();
        }

        return $transaction;
    }

    private function isValidTransactionId(mixed $id): bool
    {
        if (is_int($id)) {
            return $id > 0;
        }

        return is_string($id)
            && strlen($id) <= 20
            && preg_match('/\A[1-9][0-9]*\z/D', $id) === 1;
    }

    /** @return never */
    private function reject(): void
    {
        throw new PaymentException('Failed to verify transaction');
    }
}
