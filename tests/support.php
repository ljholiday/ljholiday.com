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

/**
 * Required by every test that flips a global operational_settings value (suspended,
 * ai_daily_budget_cents, research_enabled, publication_enabled, ...) or runs the task
 * Dispatcher, called immediately after the PDO connection is available and held for the
 * remainder of the process. operational_settings and the tasks table are shared, global state
 * on the one real ljholiday database -- there is no per-test copy of either. Without this, one
 * test process temporarily enabling something (to exercise it) is a real window in which a
 * second, concurrently running test process (a developer running one composer test:* command
 * while another is already running, or two running in parallel in CI) could see that setting
 * enabled and act for real, or have the first process's Dispatcher::run() claim and execute the
 * second's own pending tasks under the first's temporarily widened settings. Acquiring this
 * named lock for the whole process serializes every such test against every other one, so no
 * two ever have their settings-mutating/dispatcher-running windows overlap; a plain read-only
 * test (tests/commerce.php, tests/run.php) that touches neither never needs it.
 *
 * A generous wait, not a zero-timeout failure: contention here means another test is already
 * doing real work, not a bug, and the right response is to wait for it, not to abort. MySQL
 * also releases a session's GET_LOCK automatically if its connection ever closes without an
 * explicit release (a fatal error, an uncaught exception, a killed process), so a crashed
 * holder cannot wedge this lock permanently.
 */
function acquireSharedTestLock(PDO $pdo): void
{
    $lockName = 'ljholiday:test-suite';
    $statement = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $statement->execute([$lockName, 600]);
    if ((int) $statement->fetchColumn() !== 1) {
        fwrite(STDERR, "Refusing to run: could not acquire the shared test-suite lock within 600 seconds. Another test process appears to be stuck holding it -- investigate before retrying.\n");
        exit(1);
    }

    register_shutdown_function(static function () use ($pdo, $lockName): void {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    });
}
