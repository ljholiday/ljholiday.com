<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Agent\PresentationSkinLookup;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;

/** Dynamically routes a published product's slug to its storefront page. */
final class ProductController
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly PresentationSkinLookup $skins,
        private readonly View $view,
    ) {
    }

    public function show(Request $request, string $slug): Response
    {
        $product = $this->products->find($slug);
        if ($product === null || $product['status'] !== 'published') {
            return Response::html('<h1>Not found</h1>', 404);
        }

        return match ($product['product_type']) {
            'redirect' => Response::redirect((string) $product['metadata']['url']),
            'page' => $this->renderSkinned('product', $product, [
                'title' => $product['name'],
                'description' => (string) ($product['metadata']['description'] ?? ''),
            ]),
            'digital' => $this->renderSkinned('buy', $product, [
                'title' => $product['name'],
                'slug' => $slug,
                'amountCents' => (int) ($product['metadata']['amount_cents'] ?? 0),
                'currency' => strtoupper((string) ($product['metadata']['currency'] ?? 'usd')),
            ]),
            default => Response::html('<h1>Not found</h1>', 404),
        };
    }

    /** @param array<string, mixed> $product @param array<string, mixed> $data */
    private function renderSkinned(string $template, array $product, array $data): Response
    {
        $skin = $this->skins->forWebsitePage($template);

        return Response::html($this->view->render($template, [
            ...$data,
            'themeKey' => $skin['theme_key'] ?? 'minimal',
            'headline' => $skin['headline'] ?? null,
            'subcopy' => $skin['subcopy'] ?? null,
        ]));
    }
}
