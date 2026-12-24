<?php

declare(strict_types=1);

use LjHoliday\App\Controller\AdminAcquisitionController;
use LjHoliday\App\Controller\AdminAuthController;
use LjHoliday\App\Controller\AdminControlsController;
use LjHoliday\App\Controller\AdminDashboardController;
use LjHoliday\App\Controller\CheckoutController;
use LjHoliday\App\Controller\HomeController;
use LjHoliday\App\Controller\OrderController;
use LjHoliday\App\Controller\ProductController;
use LjHoliday\App\Controller\PublicSlugController;
use LjHoliday\App\Controller\SiteController;
use LjHoliday\App\Controller\StripeWebhookController;
use LjHoliday\App\Controller\WebsiteController;
use LjHoliday\Framework\Application;

return static function (Application $app): void {
    $app->router()->get('/', [HomeController::class, 'index'], 'home');
    $app->router()->get('/hello/{name}', [HomeController::class, 'hello'], 'hello');

    $app->router()->post('/buy/{slug}', [CheckoutController::class, 'start'], 'checkout.start');
    $app->router()->get('/orders/{accessKey}', [OrderController::class, 'show'], 'orders.show');
    $app->router()->get('/orders/{accessKey}/download', [OrderController::class, 'download'], 'orders.download');
    $app->router()->post('/stripe/webhook', [StripeWebhookController::class, 'handle'], 'stripe.webhook');

    // Registered before the catch-all below so a product can never be slugged "admin".
    $app->router()->get('/admin/login', [AdminAuthController::class, 'showLogin'], 'admin.login');
    $app->router()->post('/admin/login', [AdminAuthController::class, 'login'], 'admin.login.submit');
    $app->router()->post('/admin/logout', [AdminAuthController::class, 'logout'], 'admin.logout');
    $app->router()->get('/admin', [AdminDashboardController::class, 'financials'], 'admin.dashboard');
    $app->router()->get('/admin/financials', [AdminDashboardController::class, 'financials'], 'admin.financials');
    $app->router()->get('/admin/activity', [AdminDashboardController::class, 'activity'], 'admin.activity');
    $app->router()->get('/admin/commerce', [AdminDashboardController::class, 'commerce'], 'admin.commerce');
    $app->router()->get('/admin/infrastructure', [AdminDashboardController::class, 'infrastructure'], 'admin.infrastructure');
    $app->router()->get('/admin/controls', [AdminDashboardController::class, 'controls'], 'admin.controls');
    $app->router()->post('/admin/controls/suspend', [AdminControlsController::class, 'suspend'], 'admin.controls.suspend');
    $app->router()->post('/admin/controls/resume', [AdminControlsController::class, 'resume'], 'admin.controls.resume');
    $app->router()->post('/admin/controls/budget', [AdminControlsController::class, 'setBudget'], 'admin.controls.budget');
    $app->router()->post('/admin/controls/timezone', [AdminControlsController::class, 'setTimezone'], 'admin.controls.timezone');
    $app->router()->post('/admin/controls/objectives', [AdminControlsController::class, 'createObjective'], 'admin.controls.objectives.create');
    $app->router()->post('/admin/controls/objectives/{id}', [AdminControlsController::class, 'updateObjective'], 'admin.controls.objectives.update');
    $app->router()->get('/admin/acquisition', [AdminDashboardController::class, 'acquisition'], 'admin.acquisition');
    $app->router()->post('/admin/acquisition/listening', [AdminAcquisitionController::class, 'setListeningEnabled'], 'admin.acquisition.listening');
    $app->router()->post('/admin/acquisition/publication', [AdminAcquisitionController::class, 'setPublicationEnabled'], 'admin.acquisition.publication');
    $app->router()->post('/admin/acquisition/accounts/{id}/disable', [AdminAcquisitionController::class, 'disableAccount'], 'admin.acquisition.accounts.disable');
    $app->router()->post('/admin/acquisition/accounts/{id}/resume', [AdminAcquisitionController::class, 'resumeAccount'], 'admin.acquisition.accounts.resume');
    $app->router()->post('/admin/acquisition/campaigns/{id}/pause', [AdminAcquisitionController::class, 'pauseCampaign'], 'admin.acquisition.campaigns.pause');
    $app->router()->post('/admin/acquisition/campaigns/{id}/terminate', [AdminAcquisitionController::class, 'terminateCampaign'], 'admin.acquisition.campaigns.terminate');

    // Registered before the catch-all below so a product can never be slugged "website".
    $app->router()->get('/website', [WebsiteController::class, 'index'], 'website.index');
    $app->router()->get('/website/calculator', [WebsiteController::class, 'calculator'], 'website.calculator');

    // An agent-created site's own sub-page. Two segments, so this never shadows the
    // single-segment catch-all below, and -- being registered after every more specific
    // two-segment route above (e.g. /website/calculator, /orders/{accessKey}) -- never shadows
    // any of those either; it only ever matches a path none of them already claimed.
    $app->router()->get('/{site}/{page}', [SiteController::class, 'showPage'], 'sites.page');

    // Catch-all: must stay last so it never shadows a more specific route above. Tries a
    // published product first, then an agent-created site's own index page.
    $app->router()->get('/{slug}', [PublicSlugController::class, 'show'], 'product.show');
};
