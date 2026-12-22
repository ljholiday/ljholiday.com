<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Admin\AdminSession;
use LjHoliday\App\Admin\LoginAttemptRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;

/** Login, logout: the only unauthenticated door into the admin dashboard. */
final class AdminAuthController
{
    public function __construct(
        private readonly AdminSession $session,
        private readonly LoginAttemptRepository $attempts,
        private readonly View $view,
        private readonly string $passwordHash,
        private readonly int $maxAttempts,
        private readonly int $lockoutMinutes,
    ) {
    }

    public function showLogin(Request $request): Response
    {
        if ($this->session->isAuthenticated()) {
            return Response::redirect('/admin');
        }

        return $this->renderLogin(null, false);
    }

    public function login(Request $request): Response
    {
        $ip = $request->remoteAddress();

        if ($this->attempts->recentFailureCount($ip, $this->lockoutMinutes) >= $this->maxAttempts) {
            return $this->renderLogin('Too many failed attempts. Try again in a few minutes.', true, 429);
        }

        $password = (string) $request->input('password', '');
        $valid = $this->passwordHash !== '' && password_verify($password, $this->passwordHash);
        $this->attempts->record($ip, $valid);

        if (!$valid) {
            return $this->renderLogin('Invalid password.', false, 401);
        }

        $this->session->login();

        return Response::redirect('/admin');
    }

    public function logout(Request $request): Response
    {
        $this->session->logout();

        return Response::redirect('/admin/login');
    }

    private function renderLogin(?string $error, bool $lockedOut, int $status = 200): Response
    {
        return Response::html($this->view->render('admin.login', [
            'title' => 'Admin login',
            'csrfToken' => $this->session->csrfToken(),
            'error' => $error,
            'lockedOut' => $lockedOut,
        ]), $status);
    }
}
