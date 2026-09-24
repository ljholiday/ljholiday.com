<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\Framework\Application;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;

final class HomeController
{
    public function __construct(
        private readonly View $view,
        private readonly Application $app,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::html($this->view->render('home', [
            'title' => $this->app->config('app.name'),
        ]));
    }

    public function hello(Request $request, string $name): Response
    {
        return Response::json(['hello' => $name]);
    }
}
