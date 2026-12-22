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
    ],
];
