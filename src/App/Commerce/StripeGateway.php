<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\Webhook;

/**
 * The one place Stripe's SDK is configured and the webhook signature is checked. Every real
 * Stripe call in the application -- Checkout, product/price provisioning -- goes through
 * client(), so the test-mode enforcement here covers all of it structurally, not just one
 * caller: until live_authorized is explicitly set, the configured key must itself be test-mode
 * (sk_test_/rk_test_), independent of APP_ENV.
 */
final class StripeGateway
{
    /** @param array{checkout_enabled: bool, stripe_key: string, stripe_webhook_secret: string, stripe_checkout_origin: string, stripe_mock_url: string, live_authorized: bool} $config */
    public function __construct(private readonly array $config)
    {
    }

    public function client(): StripeClient
    {
        if ($this->config['stripe_key'] === '') {
            throw new RuntimeException('Stripe is not configured: STRIPE_SECRET_KEY is empty.');
        }
        $this->assertTestModeUnlessLiveAuthorized();

        $http = new CurlClient();
        $http->setConnectTimeout(3);
        $http->setTimeout(8);
        ApiRequestor::setHttpClient($http);

        $options = ['api_key' => $this->config['stripe_key'], 'max_network_retries' => 1];
        if ($this->config['stripe_mock_url'] !== '') {
            $options['api_base'] = $this->config['stripe_mock_url'];
        }

        return new StripeClient($options);
    }

    /** Verifies the signature over the exact raw request body. Throws on an invalid signature. */
    public function verifyWebhook(string $payload, string $signatureHeader): Event
    {
        if ($this->config['stripe_webhook_secret'] === '') {
            throw new RuntimeException('Stripe is not configured: STRIPE_WEBHOOK_SECRET is empty.');
        }

        return Webhook::constructEvent($payload, $signatureHeader, $this->config['stripe_webhook_secret']);
    }

    public function checkoutOrigin(): string
    {
        return $this->config['stripe_mock_url'] !== '' ? $this->config['stripe_mock_url'] : $this->config['stripe_checkout_origin'];
    }

    public function checkoutEnabled(): bool
    {
        return $this->config['checkout_enabled'];
    }

    /** A loopback mock key (used by every test fixture) is always test-mode-shaped already, so this never needs special-casing for tests. */
    private function assertTestModeUnlessLiveAuthorized(): void
    {
        if ($this->config['live_authorized']) {
            return;
        }

        $key = $this->config['stripe_key'];
        if (!str_starts_with($key, 'sk_test_') && !str_starts_with($key, 'rk_test_')) {
            throw new RuntimeException(
                'Stripe test mode is enforced: STRIPE_SECRET_KEY must be a test-mode key '
                . '(sk_test_/rk_test_) until COMMERCE_LIVE_AUTHORIZED is explicitly set.',
            );
        }
    }
}
