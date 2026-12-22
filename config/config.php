<?php

declare(strict_types=1);

// Deployment values enter the application here and nowhere else.
$env = static function (string $key, ?string $default = null): ?string {
    $value = $_ENV[$key] ?? $_SERVER[$key] ?? $default;

    return is_string($value) ? $value : $default;
};

$boolean = static fn (string $key, bool $default): bool => filter_var(
    $env($key, $default ? 'true' : 'false'),
    FILTER_VALIDATE_BOOL,
);

return [
    'app' => [
        'name' => $env('APP_NAME', 'Lonn Holiday'),
        'environment' => $env('APP_ENV', 'production'),
        'debug' => $boolean('APP_DEBUG', false),
        'url' => rtrim((string) $env('APP_URL', 'http://localhost'), '/'),
    ],
    'paths' => [
        'root' => BASE_PATH,
        'templates' => BASE_PATH . '/templates',
        'storage' => BASE_PATH . '/storage',
    ],
    'database' => [
        'host' => $env('DB_HOST', '127.0.0.1'),
        'port' => $env('DB_PORT', '3306'),
        'name' => $env('DB_DATABASE', 'ljholiday'),
        'user' => $env('DB_USERNAME', 'ljholiday'),
        'password' => $env('DB_PASSWORD', ''),
        'charset' => $env('DB_CHARSET', 'utf8mb4'),
        // Shared hosting commonly prefixes database names with the hosting account name
        // (e.g. "acct_ljholiday"). Migrations refuse to run outside this pattern; override
        // it per environment if a deployment's real database name does not fit it.
        'migration_name_pattern' => $env('DB_MIGRATION_NAME_PATTERN', '/^(?:[a-z0-9_]+_)?ljholiday$/i'),
    ],
    'commerce' => [
        'checkout_enabled' => $boolean('CHECKOUT_ENABLED', false),
        'stripe_key' => $env('STRIPE_SECRET_KEY', ''),
        'stripe_webhook_secret' => $env('STRIPE_WEBHOOK_SECRET', ''),
        'stripe_checkout_origin' => $env('STRIPE_CHECKOUT_ORIGIN', 'https://checkout.stripe.com'),
        // Loopback-only: points Stripe API calls at a local test fixture instead of stripe.com.
        'stripe_mock_url' => $env('STRIPE_MOCK_URL', ''),
        // Independent of CHECKOUT_ENABLED and of APP_ENV: until this is explicitly true,
        // StripeGateway refuses to use any key that is not itself test-mode-prefixed, so a
        // production deployment can run with real traffic while commerce stays in test mode
        // until the owner separately authorizes live Stripe provisioning and payment.
        'live_authorized' => $boolean('COMMERCE_LIVE_AUTHORIZED', false),
    ],
    'communications' => [
        'outbound_enabled' => $boolean('OUTBOUND_MAIL_ENABLED', false),
        'identities' => [
            'sales' => $env('MAIL_IDENTITY_SALES', 'sales@ljholiday.com'),
            'support' => $env('MAIL_IDENTITY_SUPPORT', 'support@ljholiday.com'),
            'info' => $env('MAIL_IDENTITY_INFO', 'info@ljholiday.com'),
        ],
        // Local integration only: writes .eml files here instead of calling mail(). Leave
        // blank in production.
        'mail_spool' => $env('MAIL_SPOOL', ''),
        'mail_envelope_from' => $env('MAIL_ENVELOPE_FROM', ''),
        'imap' => [
            'host' => $env('IMAP_HOST', ''),
            'port' => (int) $env('IMAP_PORT', '993'),
            'tls' => $boolean('IMAP_TLS', true),
            'username' => $env('IMAP_USERNAME', ''),
            'password' => $env('IMAP_PASSWORD', ''),
            'mailbox' => $env('IMAP_MAILBOX', 'INBOX'),
        ],
    ],
    'agent' => [
        'ai_api_key' => $env('AI_API_KEY', ''),
        // Loopback-only, for tests/agent.php. Leave blank in production.
        'ai_api_base' => $env('AI_API_BASE', 'https://api.anthropic.com'),
        'ai_model' => $env('AI_MODEL', ''),
        'ai_max_tokens' => (int) $env('AI_MAX_TOKENS', '1024'),
        'ai_input_price_cents_per_1k' => (float) $env('AI_INPUT_PRICE_CENTS_PER_1K', '0'),
        'ai_output_price_cents_per_1k' => (float) $env('AI_OUTPUT_PRICE_CENTS_PER_1K', '0'),
    ],
    // Commercial research: provider-independent -- BraveSearchProvider is one implementation
    // of the SearchProvider interface, against Brave's own documented Web Search API shape.
    'research' => [
        'search_api_key' => $env('SEARCH_API_KEY', ''),
        // Loopback-only, for tests/research.php and tests/e2e.php. Leave as the real API
        // origin everywhere else.
        'search_api_base' => $env('SEARCH_API_BASE', 'https://api.search.brave.com'),
        // What one search query actually costs against the configured plan, in cents. 0 is a
        // real, honest value for a free-tier plan, not a placeholder -- whatever this is set
        // to is reserved against both budget ceilings before every query, the same discipline
        // AI inference already uses, so research spending can never bypass the operating
        // budget by running outside that reservation.
        'cost_cents_per_query' => (float) $env('SEARCH_COST_CENTS_PER_QUERY', '0'),
        // Loopback-only, for tests/agent.php and tests/e2e.php, which retrieve a search
        // result's own page from a local fixture. Disables PageContentFetcher's SSRF
        // protection entirely -- must never be true outside a test process; bin/console
        // preflight fails outright if this is ever set in a real environment's configuration.
        'allow_private_hosts' => $boolean('PAGE_FETCHER_ALLOW_PRIVATE_HOSTS', false),
    ],
];
