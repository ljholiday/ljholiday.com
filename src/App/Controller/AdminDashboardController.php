<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Admin\AdminSession;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;

final class AdminDashboardController
{
    public function __construct(
        private readonly AdminSession $session,
        private readonly View $view,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::html($this->view->render('admin.dashboard', [
            'title' => 'Admin',
            'csrfToken' => $this->session->csrfToken(),
        ]));
    }
}
