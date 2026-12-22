<?php

declare(strict_types=1);

/**
 * Exercises the admin dashboard's authentication end to end: login, CSRF, login rate limiting,
 * session idle expiration, and logout. Drives a real local HTTP server (php -S) serving the
 * actual application via startAdminTestServer() (tests/support.php) -- PHP's native
 * session_start()/$_SESSION/cookie handling is tied to real HTTP headers, which an in-process
 * Request object does not carry. No network access and no real credential; the password itself
 * is a throwaway value fixed in this file.
 */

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

[$process, $port] = startAdminTestServer([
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
    $unauth = adminTestRequest($ch, 'GET', "{$base}/admin");
    $check($unauth['status'] === 302 && $unauth['location'] === '/admin/login', 'an unauthenticated request to /admin is redirected to the login page');

    // --- 2. The login page carries a CSRF token ---
    $loginPage = adminTestRequest($ch, 'GET', "{$base}/admin/login");
    $check($loginPage['status'] === 200, 'the login page itself loads');
    $csrf = adminTestExtractCsrf($loginPage['body']);
    $check($csrf !== null && strlen($csrf) === 64, 'the login page embeds a 32-byte (hex) CSRF token');

    // --- 3. A POST with no (or a wrong) CSRF token is refused before the password is even checked ---
    $noCsrf = adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => $password]);
    $check($noCsrf['status'] === 419, 'a login POST with no CSRF token is refused');
    $wrongCsrf = adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => $password, '_csrf' => 'not-the-real-token']);
    $check($wrongCsrf['status'] === 419, 'a login POST with a wrong CSRF token is refused');

    // --- 4. A wrong password is refused, with the real reason, and recorded ---
    $wrongPassword = adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => 'not it', '_csrf' => $csrf]);
    $check($wrongPassword['status'] === 401 && str_contains($wrongPassword['body'], 'Invalid password'), 'a wrong password is refused with a 401 and a real error message');
    $check((int) $pdo->query("SELECT COUNT(*) FROM admin_login_attempts WHERE ip_address = '127.0.0.1' AND succeeded = 0")->fetchColumn() === 1, 'the failed attempt is recorded');

    // --- 5. Rate limiting: the configured maximum (3) tries are each checked normally; the
    // next attempt after that many failures is locked out before the password is even looked at ---
    adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => 'still wrong', '_csrf' => $csrf]); // attempt 2 of 3
    $thirdTry = adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => 'also wrong', '_csrf' => $csrf]); // attempt 3 of 3
    $check($thirdTry['status'] === 401, 'the 3rd attempt is still checked normally -- the configured maximum is tries allowed, not tries before this one');
    $lockedOut = adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => 'also wrong again', '_csrf' => $csrf]);
    $check($lockedOut['status'] === 429 && str_contains($lockedOut['body'], 'Too many failed attempts'), 'the 4th attempt, after 3 failures, is locked out');
    $stillLockedOut = adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => $password, '_csrf' => $csrf]);
    $check($stillLockedOut['status'] === 429, 'the correct password is also refused while locked out -- lockout is not bypassed by finally guessing right');

    $clearAttempts();

    // --- 6. The correct password, once not locked out, logs in and reaches the dashboard ---
    $freshLogin = adminTestRequest($ch, 'GET', "{$base}/admin/login");
    $freshCsrf = adminTestExtractCsrf($freshLogin['body']);
    $loggedIn = adminTestRequest($ch, 'POST', "{$base}/admin/login", ['password' => $password, '_csrf' => $freshCsrf]);
    $check($loggedIn['status'] === 302 && $loggedIn['location'] === '/admin', 'a correct password logs in and redirects to the dashboard');

    $dashboard = adminTestRequest($ch, 'GET', "{$base}/admin");
    $check($dashboard['status'] === 200 && str_contains($dashboard['body'], 'LJHoliday admin'), 'the authenticated session reaches the real dashboard');
    $postLoginCsrf = adminTestExtractCsrf($dashboard['body']);
    $check($postLoginCsrf !== null && $postLoginCsrf !== $freshCsrf, 'the CSRF token is rotated on login, not reused from the pre-login session');

    // --- 7. Explicit logout actually ends the session ---
    $logout = adminTestRequest($ch, 'POST', "{$base}/admin/logout", ['_csrf' => $postLoginCsrf]);
    $check($logout['status'] === 302 && $logout['location'] === '/admin/login', 'logout redirects to the login page');
    $afterLogout = adminTestRequest($ch, 'GET', "{$base}/admin");
    $check($afterLogout['status'] === 302 && $afterLogout['location'] === '/admin/login', 'the dashboard is refused again immediately after logout');
} finally {
    proc_terminate($process);
    $clearAttempts();
}

// --- 8. Idle session expiration, against a second instance configured with a 0-minute idle
// timeout -- any elapsed time at all expires it. ---
$clearAttempts();
[$idleProcess, $idlePort] = startAdminTestServer([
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

    $idleLoginPage = adminTestRequest($ch2, 'GET', "{$idleBase}/admin/login");
    $idleCsrf = adminTestExtractCsrf($idleLoginPage['body']);
    $idleLogin = adminTestRequest($ch2, 'POST', "{$idleBase}/admin/login", ['password' => $password, '_csrf' => $idleCsrf]);
    $check($idleLogin['status'] === 302, 'login succeeds against the idle-expiration test instance');

    sleep(2);

    $expired = adminTestRequest($ch2, 'GET', "{$idleBase}/admin");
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
