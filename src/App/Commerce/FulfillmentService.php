<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use DomainException;
use LjHoliday\App\Business\ActivityLog;
use LjHoliday\App\Business\BusinessRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\ReferralRepository;
use RuntimeException;

/**
 * Verifies a Checkout Session or payment event against the order and product it claims to
 * belong to, then records the deterministic, auditable consequence: a paid order and a
 * ledger entry. This never decides anything on its own judgment; it only confirms what
 * Stripe reports and applies LJHoliday's own rules to it.
 */
final class FulfillmentService
{
    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly OrderRepository $orders,
        private readonly ProductRepository $products,
        private readonly LedgerRepository $ledger,
        private readonly ActivityLog $activity,
        private readonly ReferralRepository $referrals,
        private readonly BusinessRepository $businesses,
    ) {
    }

    /** Returns the session's Stripe status ('paid' once fulfilled, otherwise its own status string). */
    public function fulfillFromSession(string $sessionId): string
    {
        if (!preg_match('/^cs_(?:test|live)_[a-zA-Z0-9]{1,220}$/D', $sessionId)) {
            throw new DomainException('Invalid Checkout session identifier.');
        }

        $session = $this->stripe->client()->checkout->sessions->retrieve($sessionId, ['expand' => ['line_items']]);
        if ($session->id !== $sessionId) {
            throw new DomainException('Checkout session does not match the request.');
        }

        $orderId = $session->metadata->ljholiday_order_id ?? null;
        if (!is_numeric($orderId)) {
            // Another application's Checkout Session on the same shared Stripe merchant
            // account, identified distinctly from every other failure below so a caller that
            // receives events account-wide (the webhook) can skip it silently, not as an error.
            throw new OutsideLjHolidayCommerceException('Checkout session is outside LJHoliday commerce.');
        }

        $order = $this->orders->find((int) $orderId);
        if ($order === null || ($order['session_id'] !== null && $order['session_id'] !== $sessionId)) {
            throw new DomainException('Checkout session does not match the order.');
        }
        if ($session->status !== 'complete' || $session->payment_status !== 'paid') {
            return (string) $session->status;
        }

        $product = $this->products->findById((int) $order['product_id']);
        if ($product === null) {
            throw new RuntimeException('Order references a product that no longer exists.');
        }

        $this->verifyPaidSession($session, $product);

        $email = $session->customer_details->email ?? '';
        $intent = is_string($session->payment_intent) ? $session->payment_intent : '';
        $newlyPaid = $this->orders->markPaid($sessionId, $intent, $email, (int) $session->amount_total, (string) $session->currency, (int) $orderId);

        if ($newlyPaid) {
            $ledgerEntryId = $this->ledger->record(
                entryType: 'revenue',
                amountCents: (int) $session->amount_total,
                description: "Order #{$orderId} ({$product['slug']})",
                productId: (int) $product['id'],
                currency: (string) $session->currency,
                source: 'stripe',
                externalReference: $intent !== '' ? $intent : null,
            );

            $ljref = (string) ($session->metadata->ljh_ref ?? '');
            $referral = $ljref !== '' ? $this->referrals->findByToken($ljref) : null;
            $ljholiday = $this->businesses->findBySlug('ljholiday');
            if ($referral !== null && $ledgerEntryId !== null && $ljholiday !== null && (int) $referral['business_id'] === (int) $ljholiday['id']) {
                $this->referrals->recordConversion((int) $referral['id'], $ledgerEntryId);
            }

            if ($this->ledger->isFirstEverRevenue()) {
                $this->activity->record(
                    category: 'commerce',
                    summary: "First paying customer: order #{$orderId} ({$product['slug']}).",
                    subjectType: 'order',
                    subjectId: (string) $orderId,
                    requiresOwnerAttention: true,
                );
            }
        }

        return 'paid';
    }

    /** Records a refund or dispute as a full reversal of the order's revenue. Idempotent. */
    public function reverse(string $paymentIntent, string $reason): void
    {
        if (!preg_match('/^pi_[a-zA-Z0-9]{1,220}$/D', $paymentIntent)) {
            return;
        }

        $order = $this->orders->findByPaymentIntent($paymentIntent);
        if ($order === null || $order['amount_total_cents'] === null) {
            return;
        }

        $this->ledger->record(
            entryType: 'expense',
            amountCents: (int) $order['amount_total_cents'],
            description: "Reversal ({$reason}) for order #{$order['id']}",
            productId: (int) $order['product_id'],
            currency: (string) $order['currency'],
            source: 'stripe',
            externalReference: $paymentIntent . ':reversal',
        );
        $this->recordReversal((int) $order['id'], $paymentIntent, $reason, (int) $order['amount_total_cents']);
    }

    private function recordReversal(int $orderId, string $paymentIntent, string $reason, int $amountCents): void
    {
        // INSERT IGNORE: a second webhook delivery of the same refund must not throw.
        $this->orders->recordReversal($orderId, $paymentIntent, $reason, $amountCents);
    }

    private function verifyPaidSession(object $session, array $product): void
    {
        $metadata = $product['metadata'];
        $priceId = (string) ($metadata['stripe_price_id'] ?? '');
        $amountCents = (int) ($metadata['amount_cents'] ?? 0);
        $currency = (string) ($metadata['currency'] ?? 'usd');
        $lines = $session->line_items->data ?? [];
        $email = $session->customer_details->email ?? '';

        if ($session->mode !== 'payment' || $session->currency !== $currency
            || $session->amount_subtotal !== $amountCents
            || !is_int($session->amount_total) || $session->amount_total < $amountCents
            || count($lines) !== 1 || ($session->line_items->has_more ?? true)
            || ($lines[0]->price->id ?? '') !== $priceId || $lines[0]->quantity !== 1
            || !preg_match('/^pi_[a-zA-Z0-9]{1,220}$/D', (string) ($session->payment_intent ?? ''))
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            throw new RuntimeException('Paid Checkout session failed storefront verification.');
        }
    }

}
