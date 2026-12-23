<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Agent\PresentationSkinLookup;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;

/** The public-facing site: who LJHoliday is, what it has published, and free standalone resources. */
final class WebsiteController
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly PresentationSkinLookup $skins,
        private readonly View $view,
    ) {
    }

    public function index(Request $request): Response
    {
        $digitalProducts = array_values(array_filter(
            $this->products->all('published'),
            static fn (array $product): bool => $product['product_type'] === 'digital',
        ));
        $skin = $this->skins->forWebsitePage('index');

        return Response::html($this->view->render('website/index', [
            'title' => 'LJHoliday',
            'digitalProducts' => $digitalProducts,
            'themeKey' => $skin['theme_key'] ?? 'minimal',
            'headline' => $skin['headline'] ?? null,
            'subcopy' => $skin['subcopy'] ?? null,
        ]));
    }

    public function calculator(Request $request): Response
    {
        $skin = $this->skins->forWebsitePage('calculator');

        return Response::html($this->view->render('website/calculator', [
            'title' => 'Cash-Flow Forecast Calculator — LJHoliday',
            'themeKey' => $skin['theme_key'] ?? 'minimal',
        ]));
    }
}
