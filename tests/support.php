<?php

declare(strict_types=1);

/**
 * Required by every test file immediately after loading bootstrap/app.php, before any query
 * runs: a test must never execute against a production environment, regardless of which
 * database it happens to be pointed at. config('app.environment') itself defaults to
 * 'production' when APP_ENV is unset (config/config.php), so an unconfigured environment is
 * refused too -- this check never assumes an ambiguous environment is safe.
 */
function refuseInProduction(LjHoliday\Framework\Application $app): void
{
    if ($app->config('app.environment') === 'production') {
        fwrite(STDERR, "Refusing to run: APP_ENV is production. Tests never run against a production environment.\n");
        exit(1);
    }
}
