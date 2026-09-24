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
];
