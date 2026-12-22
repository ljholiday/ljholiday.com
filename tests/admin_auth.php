<?php

declare(strict_types=1);

/**
 * Exercises the admin dashboard's authentication end to end: login, CSRF, login rate limiting,
 * session idle expiration, and logout. Unlike every other test suite here, this one drives a
 * real local HTTP server (php -S) serving the actual application, rather than calling
 * $app->handle() in-process -- PHP's native session_start()/$_SESSION/cookie handling is tied
 * to real HTTP headers, which an in-process Request object does not carry. No network access
 * and no real credential; the password itself is a throwaway value fixed in this file.
 */

$findPort = static function (): int {
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket !== false) {
            $name = stream_socket_get_name($socket, false);
            fclose($socket);

            return (int) substr($name, strrpos($name, ':') + 1);
        }
    }
    fwrite(STDERR, "Could not find a free loopback port.\n");
    exit(1);
};
$waitForPort = static function (int $port): void {
    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline && !@fsockopen('127.0.0.1', $port)) {
        usleep(50_000);
    }
};

/**
 * Starts a real php -S instance serving the actual application, with the given env overrides
 * applied before bootstrap/app.php loads -- the same mechanism tests/model_router.php uses for
 * legacy env vars, just applied through a tiny router wrapper instead of $_ENV directly, since
 * this process is a separate one from this test script's own.
 *
 * @param array<string, string> $env
 * @return array{resource, int, string}
 */
$startServer = static function (array $env) use ($findPort, $waitForPort): array {
    $routerPath = tempnam(sys_get_temp_dir(), 'ljholiday-admin-router-') . '.php';
    $assignments = '';
    foreach ($env as $key => $value) {
        $assignments .= '$_ENV[' . var_export($key, true) . '] = ' . var_export($value, true) . ";\n";
    }
    file_put_contents(
        $routerPath,
        "<?php\ndeclare(strict_types=1);\n{$assignments}require " . var_export(dirname(__DIR__) . '/public/index.php', true) . ";\n",
    );

    $port = $findPort();
    $process = proc_open(
        ['php', '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public', $routerPath],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "Could not start the admin test server.\n");
        exit(1);
    }
    $waitForPort($port);

    return [$process, $port, $routerPath];
};

/**
 * One HTTP request against a running test server, with a curl handle's cookie engine carried
 * across calls by the caller (persisting cookies exactly like a real browser would, in memory,
 * no file needed).
 *
 * @param array<string, string> $fields
 * @return array{status: int, body: string, location: ?string}
 */
$request = static function ($ch, string $method, string $url, array $fields = []): array {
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
};

$extractCsrf = static function (string $body): ?string {
    return preg_match('/name="_csrf" value="([a-f0-9]+)"/', $body, $match) ? $match[1] : null;
};

$app = require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/support.php';
refuseInProduction($app);
$pdo = $app->container()->get(PDO::class);
acquireSharedTestLock($pdo);

$failures = [];
$check = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        $failures[] = $message;
    }
};

// Rate limiting is per real IP address, against the real shared database -- 127.0.0.1 is never
// a real visitor's address, so it is always safe to clear entirely, both before and after.
$clearAttempts = static function () use ($pdo): void {
    $pdo->exec("DELETE FROM admin_login_attempts WHERE ip_address = '127.0.0.1'");
};
$clearAttempts();

$password = 'correct horse battery staple';
$passwordHash = password_hash($password, PASSWORD_DEFAULT);

[$process, $port] = $startServer([
    'ADMIN_PASSWORD_HASH' => $passwordHash,
    'ADMIN_LOGIN_MAX_ATTEMPTS' => '3',
    'ADMIN_LOGIN_LOCKOUT_MINUTES' => '15',
    'ADMIN_SESSION_IDLE_MINUTES' => '30',
    'ADMIN_SESSION_ABSOLUTE_HOURS' => '12',
]);
$base = "http://127.0.0.1:{$port}";

try {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_COOKIEFILE, ''); // enables curl's in-memory cookie engine, no file

    // --- 1. Unauthenticated access is refused, not served ---
    $unauth = $request($ch, 'GET', "{$base}/admin");
    $check($unauth['status'] === 302 && $unauth['location'] === '/admin/login', 'an unauthenticated request to /admin is redirected to the login page');

    // --- 2. The login page carries a CSRF token ---
    $loginPage = $request($ch, 'GET', "{$base}/admin/login");
    $check($loginPage['status'] === 200, 'the login page itself loads');
    $csrf = $extractCsrf($loginPage['body']);
    $check($csrf !== null && strlen($csrf) === 64, 'the login page embeds a 32-byte (hex) CSRF token');

    // --- 3. A POST with no (or a wrong) CSRF token is refused before the password is even checked ---
    $noCsrf = $request($ch, 'POST', "{$base}/admin/login", ['password' => $password]);
    $check($noCsrf['status'] === 419, 'a login POST with no CSRF token is refused');
    $wrongCsrf = $request($ch, 'POST', "{$base}/admin/login", ['password' => $password, '_csrf' => 'not-the-real-token']);
    $check($wrongCsrf['status'] === 419, 'a login POST with a wrong CSRF token is refused');

    // --- 4. A wrong password is refused, with the real reason, and recorded ---
    $wrongPassword = $request($ch, 'POST', "{$base}/admin/login", ['password' => 'not it', '_csrf' => $csrf]);
    $check($wrongPassword['status'] === 401 && str_contains($wrongPassword['body'], 'Invalid password'), 'a wrong password is refused with a 401 and a real error message');
    $check((int) $pdo->query("SELECT COUNT(*) FROM admin_login_attempts WHERE ip_address = '127.0.0.1' AND succeeded = 0")->fetchColumn() === 1, 'the failed attempt is recorded');

    // --- 5. Rate limiting: the configured maximum (3) tries are each checked normally; the
    // next attempt after that many failures is locked out before the password is even looked at ---
    $request($ch, 'POST', "{$base}/admin/login", ['password' => 'still wrong', '_csrf' => $csrf]); // attempt 2 of 3
    $thirdTry = $request($ch, 'POST', "{$base}/admin/login", ['password' => 'also wrong', '_csrf' => $csrf]); // attempt 3 of 3
    $check($thirdTry['status'] === 401, 'the 3rd attempt is still checked normally -- the configured maximum is tries allowed, not tries before this one');
    $lockedOut = $request($ch, 'POST', "{$base}/admin/login", ['password' => 'also wrong again', '_csrf' => $csrf]);
    $check($lockedOut['status'] === 429 && str_contains($lockedOut['body'], 'Too many failed attempts'), 'the 4th attempt, after 3 failures, is locked out');
    $stillLockedOut = $request($ch, 'POST', "{$base}/admin/login", ['password' => $password, '_csrf' => $csrf]);
    $check($stillLockedOut['status'] === 429, 'the correct password is also refused while locked out -- lockout is not bypassed by finally guessing right');

    $clearAttempts();

    // --- 6. The correct password, once not locked out, logs in and reaches the dashboard ---
    $freshLogin = $request($ch, 'GET', "{$base}/admin/login");
    $freshCsrf = $extractCsrf($freshLogin['body']);
    $loggedIn = $request($ch, 'POST', "{$base}/admin/login", ['password' => $password, '_csrf' => $freshCsrf]);
    $check($loggedIn['status'] === 302 && $loggedIn['location'] === '/admin', 'a correct password logs in and redirects to the dashboard');

    $dashboard = $request($ch, 'GET', "{$base}/admin");
    $check($dashboard['status'] === 200 && str_contains($dashboard['body'], 'LJHoliday admin'), 'the authenticated session reaches the real dashboard');
    $postLoginCsrf = $extractCsrf($dashboard['body']);
    $check($postLoginCsrf !== null && $postLoginCsrf !== $freshCsrf, 'the CSRF token is rotated on login, not reused from the pre-login session');

    // --- 7. Explicit logout actually ends the session ---
    $logout = $request($ch, 'POST', "{$base}/admin/logout", ['_csrf' => $postLoginCsrf]);
    $check($logout['status'] === 302 && $logout['location'] === '/admin/login', 'logout redirects to the login page');
    $afterLogout = $request($ch, 'GET', "{$base}/admin");
    $check($afterLogout['status'] === 302 && $afterLogout['location'] === '/admin/login', 'the dashboard is refused again immediately after logout');
} finally {
    proc_terminate($process);
    $clearAttempts();
}

// --- 8. Idle session expiration, against a second instance configured with a 0-minute idle
// timeout -- any elapsed time at all expires it. ---
$clearAttempts();
[$idleProcess, $idlePort] = $startServer([
    'ADMIN_PASSWORD_HASH' => $passwordHash,
    'ADMIN_LOGIN_MAX_ATTEMPTS' => '5',
    'ADMIN_LOGIN_LOCKOUT_MINUTES' => '15',
    'ADMIN_SESSION_IDLE_MINUTES' => '0',
    'ADMIN_SESSION_ABSOLUTE_HOURS' => '12',
]);
$idleBase = "http://127.0.0.1:{$idlePort}";

try {
    $ch2 = curl_init();
    curl_setopt($ch2, CURLOPT_COOKIEFILE, '');

    $idleLoginPage = $request($ch2, 'GET', "{$idleBase}/admin/login");
    $idleCsrf = $extractCsrf($idleLoginPage['body']);
    $idleLogin = $request($ch2, 'POST', "{$idleBase}/admin/login", ['password' => $password, '_csrf' => $idleCsrf]);
    $check($idleLogin['status'] === 302, 'login succeeds against the idle-expiration test instance');

    sleep(2);

    $expired = $request($ch2, 'GET', "{$idleBase}/admin");
    $check($expired['status'] === 302 && $expired['location'] === '/admin/login', 'a session idle past the configured timeout is treated as logged out, not merely stale');
} finally {
    proc_terminate($idleProcess);
    $clearAttempts();
}

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, "Admin authentication tests passed.\n");
