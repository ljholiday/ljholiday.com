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

/**
 * Required by every test that can cause ActivityLog::record() to enqueue an
 * owner_notification.immediate task as a side effect of something else it is actually testing
 * (an uncertain AI provider call, a task's final failure, an inbound-mail problem, a webhook
 * failure) -- called immediately after the PDO connection is available, before anything else
 * runs. Pair with sweepOwnerNotificationTasksSince() in that test's own cleanup/finally block.
 *
 * Without this, a test-created owner_notification.* task row (never claimed within the test
 * itself, since none of these tests register that handler) sits pending in the shared tasks
 * table indefinitely. OWNER_NOTIFICATION_EMAIL stays unconfigured in every environment a test
 * can reach today, so an unclaimed row is harmless right now -- but if a developer later
 * configures a real owner address in this same local database and then runs `queue:work`, any
 * such leftover row would be claimed and a real email sent for an event that was never real.
 * Sweeping every test-created row at the end of each test run, every time, is what actually
 * closes that window, rather than merely documenting it as a known risk.
 */
function ownerNotificationTaskWatermark(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM tasks WHERE task_type LIKE 'owner_notification.%'")->fetchColumn();
}

/** Deletes every owner_notification.* task row created after $watermark, whatever triggered it, pending or already run. */
function sweepOwnerNotificationTasksSince(PDO $pdo, int $watermark): void
{
    $pdo->prepare("DELETE FROM tasks WHERE task_type LIKE 'owner_notification.%' AND id > ?")->execute([$watermark]);
}

/**
 * Starts a real php -S instance serving the actual application, with the given env overrides
 * applied before bootstrap/app.php loads (through a tiny router wrapper, since this is a
 * separate process from the test script's own). Shared by every admin-dashboard test
 * (tests/admin_auth.php, tests/admin_dashboard.php): PHP's native session_start()/$_SESSION/
 * cookie handling is tied to real HTTP headers, which an in-process Request object does not
 * carry, so those suites drive a real server rather than calling $app->handle() directly.
 *
 * @param array<string, string> $env
 * @return array{0: resource, 1: int, 2: string}
 */
function startAdminTestServer(array $env): array
{
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket !== false) {
            break;
        }
    }
    if (!isset($socket) || $socket === false) {
        fwrite(STDERR, "Could not find a free loopback port.\n");
        exit(1);
    }
    $name = stream_socket_get_name($socket, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    fclose($socket);

    $routerPath = tempnam(sys_get_temp_dir(), 'ljholiday-admin-router-') . '.php';
    $assignments = '';
    foreach ($env as $key => $value) {
        $assignments .= '$_ENV[' . var_export($key, true) . '] = ' . var_export($value, true) . ";\n";
    }
    file_put_contents(
        $routerPath,
        "<?php\ndeclare(strict_types=1);\n{$assignments}require " . var_export(dirname(__DIR__) . '/public/index.php', true) . ";\n",
    );

    $process = proc_open(
        ['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', $routerPath],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not start the admin test server.\n");
        exit(1);
    }

    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
        usleep(50_000);
    }

    return [$process, $port, $routerPath];
}

/**
 * One HTTP request against a running admin test server, with the caller's curl handle carrying
 * cookies across calls (CURLOPT_COOKIEFILE set to '' on that handle enables curl's in-memory
 * cookie engine, exactly like a real browser, with no file needed).
 *
 * @param array<string, string> $fields
 * @return array{status: int, body: string, location: ?string}
 */
function adminTestRequest($ch, string $method, string $url, array $fields = []): array
{
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_POSTFIELDS => $method === 'POST' ? http_build_query($fields) : null,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 5,
    ]);
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException('curl request failed: ' . curl_error($ch));
    }
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $location = null;
    if (preg_match('/^Location:\s*(\S+)/mi', $headers, $match)) {
        $location = $match[1];
    }

    return ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body, 'location' => $location];
}

function adminTestExtractCsrf(string $body): ?string
{
    return preg_match('/name="_csrf" value="([a-f0-9]+)"/', $body, $match) ? $match[1] : null;
}
