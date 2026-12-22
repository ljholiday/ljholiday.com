<?php

declare(strict_types=1);

use LjHoliday\App\Controller\HomeController;
use LjHoliday\App\Controller\ProductController;
use LjHoliday\Framework\Application;

return static function (Application $app): void {
    $app->router()->get('/', [HomeController::class, 'index'], 'home');
    $app->router()->get('/hello/{name}', [HomeController::class, 'hello'], 'hello');

    // Catch-all: must stay last so it never shadows a more specific route above.
    $app->router()->get('/{slug}', [ProductController::class, 'show'], 'product.show');
};
