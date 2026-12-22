<?php

declare(strict_types=1);

namespace LjHoliday\App\Admin;

use Closure;
use LjHoliday\Framework\Contracts\Middleware;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;

/**
 * Gates every /admin request behind AdminSession. Every other path returns immediately without
 * starting a session at all -- the public storefront has no session or CSRF concept of its own
 * and this never introduces one for it.
 */
final class AdminAuthMiddleware implements Middleware
{
    private const LOGIN_PATH = '/admin/login';

    public function __construct(private readonly AdminSession $session)
    {
    }

    public function process(Request $request, Closure $next): Response
    {
        if (!str_starts_with($request->uri(), '/admin')) {
            return $next($request);
        }

        $this->session->start();

        if ($request->method() === 'POST' && !$this->session->verifyCsrf($request->input('_csrf'))) {
            return Response::html('<h1>Request expired or invalid.</h1><p>Go back and try again.</p>', 419);
        }

        if ($request->uri() !== self::LOGIN_PATH) {
            if (!$this->session->isAuthenticated()) {
                return Response::redirect(self::LOGIN_PATH);
            }
            $this->session->touch();
        }

        return $next($request);
    }
}
