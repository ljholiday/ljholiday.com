<?php

declare(strict_types=1);

namespace LjHoliday\App\Admin;

/**
 * A PHP session scoped entirely to the admin dashboard: its own cookie name and path (/admin),
 * so it is never sent to, or confusable with, the public storefront -- which has no session or
 * login concept of its own at all. Session-bound CSRF token, idle and absolute expiration,
 * explicit logout.
 */
final class AdminSession
{
    private const COOKIE_NAME = 'ljholiday_admin_session';
    private const COOKIE_PATH = '/admin';
    private const CSRF_KEY = 'csrf_token';
    private const AUTH_KEY = 'authenticated';
    private const LOGIN_AT_KEY = 'login_at';
    private const LAST_ACTIVITY_KEY = 'last_activity';

    public function __construct(
        private readonly int $idleMinutes,
        private readonly int $absoluteHours,
        private readonly bool $secureCookie,
    ) {
    }

    public function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_name(self::COOKIE_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => self::COOKIE_PATH,
            'domain' => '',
            'secure' => $this->secureCookie,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();

        if (!isset($_SESSION[self::CSRF_KEY])) {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }
    }

    public function csrfToken(): string
    {
        return (string) ($_SESSION[self::CSRF_KEY] ?? '');
    }

    public function verifyCsrf(?string $token): bool
    {
        return is_string($token) && $token !== '' && isset($_SESSION[self::CSRF_KEY])
            && hash_equals((string) $_SESSION[self::CSRF_KEY], $token);
    }

    /** Regenerates the session id and CSRF token, then marks the session authenticated from now. */
    public function login(): void
    {
        session_regenerate_id(true);
        $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        $_SESSION[self::AUTH_KEY] = true;
        $_SESSION[self::LOGIN_AT_KEY] = time();
        $_SESSION[self::LAST_ACTIVITY_KEY] = time();
    }

    /** Expires (and logs out) a session that has been idle too long or outlived its absolute lifetime. */
    public function isAuthenticated(): bool
    {
        if (empty($_SESSION[self::AUTH_KEY])) {
            return false;
        }

        $now = time();
        $lastActivity = (int) ($_SESSION[self::LAST_ACTIVITY_KEY] ?? 0);
        $loginAt = (int) ($_SESSION[self::LOGIN_AT_KEY] ?? 0);

        if ($now - $lastActivity > $this->idleMinutes * 60 || $now - $loginAt > $this->absoluteHours * 3600) {
            $this->logout();

            return false;
        }

        return true;
    }

    public function touch(): void
    {
        $_SESSION[self::LAST_ACTIVITY_KEY] = time();
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
            }
            session_destroy();
        }
    }
}
