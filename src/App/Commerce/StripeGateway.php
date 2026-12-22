<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\Webhook;

/** The one place Stripe's SDK is configured and the webhook signature is checked. */
final class StripeGateway
{
    /** @param array{checkout_enabled: bool, stripe_key: string, stripe_webhook_secret: string, stripe_checkout_origin: string, stripe_mock_url: string} $config */
    public function __construct(private readonly array $config)
    {
    }

    public function client(): StripeClient
    {
        if ($this->config['stripe_key'] === '') {
            throw new RuntimeException('Stripe is not configured: STRIPE_SECRET_KEY is empty.');
        }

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
}
