<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

/**
 * A second, independent Stripe configuration for Provenance Disclosure's own account --
 * provenancedisclosure.com has a fully separate config/stripe.php and may or may not share
 * LJHoliday's Stripe account. Only what ProvenanceDisclosureReconciliationService actually
 * needs (a configured client, with the same test-mode enforcement every other Stripe caller in
 * this application has); StripeGateway itself is not reused because it is final and carries
 * checkout-flow configuration (checkout_enabled, webhook secret, checkout origin) that has no
 * meaning for a read-only reconciliation sweep against someone else's transactions.
 */
final class ProvenanceDisclosureStripeGateway
{
    /** @param array{stripe_key: string, stripe_mock_url: string, live_authorized: bool} $config */
    public function __construct(private readonly array $config)
    {
    }

    public function client(): StripeClient
    {
        if ($this->config['stripe_key'] === '') {
            throw new RuntimeException('Provenance Disclosure Stripe is not configured: PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY is empty.');
        }
        if (!$this->config['live_authorized']
            && !str_starts_with($this->config['stripe_key'], 'sk_test_')
            && !str_starts_with($this->config['stripe_key'], 'rk_test_')) {
            throw new RuntimeException(
                'Stripe test mode is enforced: PROVENANCE_DISCLOSURE_STRIPE_SECRET_KEY must be a test-mode key '
                . '(sk_test_/rk_test_) until COMMERCE_LIVE_AUTHORIZED is explicitly set.',
            );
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
}
