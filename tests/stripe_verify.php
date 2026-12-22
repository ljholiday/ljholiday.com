<?php

declare(strict_types=1);

/**
 * Exercises bin/console stripe:verify against a loopback Stripe fixture (no network access, no
 * real Stripe account): every required resource readable reports ok and exit 0; one resource
 * denied reports FAIL for that resource only and exit 1; an unconfigured key fails immediately
 * and clearly, never hangs or crashes.
 */

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);
acquireSharedTestLock($pdo);

$fixtureDir = sys_get_temp_dir() . '/ljholiday-stripe-verify-test-' . bin2hex(random_bytes(8));
mkdir($fixtureDir);

$port = null;
for ($attempt = 0; $attempt < 20 && $port === null; $attempt++) {
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($socket !== false) {
        $name = stream_socket_get_name($socket, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($socket);
    }
}
if ($port === null) {
    fwrite(STDERR, "Could not find a free loopback port for the Stripe fixture.\n");
    exit(1);
}

$fixtureProcess = proc_open(
    ['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/stripe-server.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['LJHOLIDAY_FIXTURE_DIR' => $fixtureDir],
);
if (!is_resource($fixtureProcess)) {
    fwrite(STDERR, "Could not start the Stripe fixture server.\n");
    exit(1);
}

$deadline = microtime(true) + 5;
while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
    usleep(50_000);
}

$cleanup = static function () use ($fixtureDir, $fixtureProcess): void {
    if (is_resource($fixtureProcess)) {
        proc_terminate($fixtureProcess);
        proc_close($fixtureProcess);
    }
    array_map('unlink', glob($fixtureDir . '/*') ?: []);
    @rmdir($fixtureDir);
};

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

$runVerify = static function (array $env): array {
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/bin/console', 'stripe:verify'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        $env,
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    return [$exit, $stdout, $stderr];
};

try {
    $baseEnv = $_ENV;
    $baseEnv['CHECKOUT_ENABLED'] = 'false'; // stripe:verify only needs the key, not checkout enabled
    $baseEnv['STRIPE_SECRET_KEY'] = 'sk_test_fixture';
    $baseEnv['STRIPE_WEBHOOK_SECRET'] = 'whsec_fixture';
    $baseEnv['STRIPE_MOCK_URL'] = "http://127.0.0.1:{$port}";

    // --- No key configured: fails immediately and clearly, not a crash ---
    $noKeyEnv = $baseEnv;
    $noKeyEnv['STRIPE_SECRET_KEY'] = '';
    [$exit, $stdout, $stderr] = $runVerify($noKeyEnv);
    $check($exit === 1, 'an unconfigured Stripe key exits 1');
    $check(str_contains($stderr, 'STRIPE_SECRET_KEY is empty'), 'an unconfigured Stripe key reports why, on stderr');

    // --- Every resource readable: every line is ok, exit 0 ---
    [$exit, $stdout, $stderr] = $runVerify($baseEnv);
    $check($exit === 0, 'every resource readable exits 0');
    foreach (['Products', 'Prices', 'Checkout Sessions', 'Payment Intents', 'Charges', 'Balance Transactions'] as $resource) {
        $check(str_contains($stdout, "ok   {$resource}: read"), "{$resource} read access reports ok");
    }
    $check(str_contains($stdout, 'cannot be'), 'the write-permissions caveat is always printed');

    // --- One resource denied: only that resource fails, exit 1, every other still ok ---
    file_put_contents($fixtureDir . '/deny_charges.flag', '1');
    [$exit, $stdout, $stderr] = $runVerify($baseEnv);
    $check($exit === 1, 'a single denied resource exits 1');
    $check(str_contains($stdout, 'FAIL Charges: read'), 'the denied resource is reported as FAIL, not silently skipped');
    $check(str_contains($stdout, 'ok   Products: read'), 'an unrelated resource denial does not affect other resources');
    unlink($fixtureDir . '/deny_charges.flag');
} finally {
    $cleanup();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Stripe permissions verification tests passed.\n");
