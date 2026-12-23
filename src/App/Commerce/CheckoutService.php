<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use DomainException;
use PDO;
use RuntimeException;

/** Creates a Stripe Checkout Session for a published digital product. */
final class CheckoutService
{
    private const PRODUCT_TYPE = 'digital';
    private const HOURLY_LIMIT = 20;

    public function __construct(
        private readonly PDO $db,
        private readonly StripeGateway $stripe,
        private readonly OrderRepository $orders,
        private readonly string $appUrl,
        private readonly string $rateLimitHashKey,
    ) {
    }

    /** @param array<string, mixed> $product as returned by ProductRepository::find() */
    public function create(array $product, string $remoteAddress, string $ljref = ''): string
    {
        if (!$this->stripe->checkoutEnabled()) {
            throw new RuntimeException('Checkout is disabled.');
        }
        if ($product['status'] !== 'published' || $product['product_type'] !== self::PRODUCT_TYPE) {
            throw new DomainException('This product is not available for purchase.');
        }
        if (!preg_match('/^[a-f0-9]{0,64}$/D', $ljref)) {
            $ljref = '';
        }

        $metadata = $product['metadata'];
        $priceId = (string) ($metadata['stripe_price_id'] ?? '');
        $amountCents = (int) ($metadata['amount_cents'] ?? 0);
        $currency = (string) ($metadata['currency'] ?? 'usd');
        if ($priceId === '' || $amountCents <= 0) {
            throw new RuntimeException('Product is missing Stripe price configuration.');
        }

        $this->rateLimit($remoteAddress);

        $order = $this->orders->create((int) $product['id']);
        $slug = (string) $product['slug'];

        $session = $this->stripe->client()->checkout->sessions->create([
            'mode' => 'payment',
            'line_items' => [['price' => $priceId, 'quantity' => 1]],
            'payment_method_types' => ['card'],
            'allow_promotion_codes' => false,
            'billing_address_collection' => 'required',
            'metadata' => ['ljholiday_product_id' => $product['id'], 'ljholiday_order_id' => $order['id'], 'ljh_ref' => $ljref],
            'payment_intent_data' => ['metadata' => ['ljholiday_product_id' => $product['id'], 'ljholiday_order_id' => $order['id'], 'ljh_ref' => $ljref]],
            'success_url' => $this->appUrl . '/orders/' . $order['access_key'] . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $this->appUrl . '/' . $slug,
        ], ['idempotency_key' => 'ljholiday-checkout-' . $order['access_key']]);

        if (!preg_match('/^cs_(?:test|live)_[a-zA-Z0-9]{1,220}$/D', $session->id ?? '')
            || $session->currency !== $currency || $session->amount_subtotal !== $amountCents
            || !is_string($session->url) || !str_starts_with($session->url, $this->stripe->checkoutOrigin() . '/')) {
            throw new RuntimeException('Checkout returned an unexpected price, currency or URL.');
        }

        $this->orders->attachSession($order['id'], $session->id);

        return $session->url;
    }

    private function rateLimit(string $remoteAddress): void
    {
        // A keyed hash buckets abusive callers without ever storing a raw IP address.
        $bucket = hash_hmac('sha256', $remoteAddress, $this->rateLimitHashKey);
        $hour = gmdate('Y-m-d H:00:00');
        $this->db->prepare(
            'INSERT INTO checkout_rate_limits (bucket, hour_start) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE hits = hits + 1',
        )->execute([$bucket, $hour]);

        $count = $this->db->prepare('SELECT hits FROM checkout_rate_limits WHERE bucket = ? AND hour_start = ?');
        $count->execute([$bucket, $hour]);
        if ((int) $count->fetchColumn() > self::HOURLY_LIMIT) {
            throw new DomainException('Too many checkout attempts. Please try again later.');
        }
    }
}
