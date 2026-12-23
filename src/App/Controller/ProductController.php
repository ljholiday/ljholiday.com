<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Agent\PresentationSkinLookup;
use LjHoliday\App\Business\PageViewRepository;
use LjHoliday\App\Business\ProductPresentationRepository;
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
        private readonly ProductPresentationRepository $presentations,
        private readonly PageViewRepository $pageViews,
        private readonly View $view,
    ) {
    }

    public function show(Request $request, string $slug): Response
    {
        $product = $this->products->find($slug);
        if ($product === null || $product['status'] !== 'published') {
            return Response::html('<h1>Not found</h1>', 404);
        }

        $this->pageViews->record('product', $slug);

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

    /**
     * $product's own presentation (headline, description, highlights -- written and revised
     * by update_product_presentation/revert_product_presentation) always takes priority over
     * the shared page-level skin's headline/subcopy: the skin is one visual setting shared
     * across every product's purchase page, but the presentation is specific to this one real
     * product, and a visitor reading about it should never see anything but its own content.
     *
     * @param array<string, mixed> $product @param array<string, mixed> $data
     */
    private function renderSkinned(string $template, array $product, array $data): Response
    {
        $skin = $this->skins->forWebsitePage($template);
        $presentation = $this->presentations->currentVersion((int) $product['id']);

        return Response::html($this->view->render($template, [
            ...$data,
            'themeKey' => $skin['theme_key'] ?? 'minimal',
            'headline' => $presentation['spec']['headline'] ?? $skin['headline'] ?? null,
            'subcopy' => $presentation === null ? ($skin['subcopy'] ?? null) : null,
            'presentationDescription' => $presentation['spec']['description'] ?? null,
            'presentationHighlights' => $presentation['spec']['highlights'] ?? [],
        ]));
    }
}
