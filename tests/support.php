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
 * second, concurrent actor could see that setting enabled and act for real, or have its own
 * pending tasks claimed under the first's temporarily widened settings.
 *
 * "Second, concurrent actor" means either another test process, or an ordinary local worker
 * that is not a test at all -- a developer's own `php bin/console queue:work`, or production
 * cron. Both go through Dispatcher::run(), which already takes Dispatcher::LOCK_NAME before
 * touching anything and safely no-ops if it cannot get it (the existing, pre-test protection
 * against two overlapping cron invocations). This function holds that *exact same* lock for a
 * test's whole process, not a separately-named one, specifically so that protection extends to
 * every ordinary worker too, not only to other tests: Dispatcher::run() detects when its own
 * connection already holds this lock (an outer test's critical section) and runs without
 * re-acquiring it, so a test's own repeated run() calls never release it early, while a
 * *different* connection's run() -- any ordinary worker's -- still contends on it exactly as it
 * always has. A plain read-only test (tests/commerce.php, tests/run.php) that touches neither
 * operational_settings nor the Dispatcher never needs this.
 *
 * A generous wait, not a zero-timeout failure: contention here means another test is already
 * doing real work, not a bug, and the right response is to wait for it, not to abort. MySQL
 * also releases a session's GET_LOCK automatically if its connection ever closes without an
 * explicit release (a fatal error, an uncaught exception, a killed process), so a crashed
 * holder cannot wedge this lock permanently.
 */
function acquireSharedTestLock(PDO $pdo): void
{
    $lockName = LjHoliday\App\Tasks\Dispatcher::LOCK_NAME;
    $statement = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $statement->execute([$lockName, 600]);
    if ((int) $statement->fetchColumn() !== 1) {
        fwrite(STDERR, "Refusing to run: could not acquire the shared dispatcher lock within 600 seconds. Another test process, or an ordinary worker, appears to be stuck holding it -- investigate before retrying.\n");
        exit(1);
    }

    register_shutdown_function(static function () use ($pdo, $lockName): void {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    });
}
