<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Business\ProductRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;

/** Dynamically routes a published product's slug to its storefront page. */
final class ProductController
{
    public function __construct(
        private readonly ProductRepository $products,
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
            'page' => Response::html($this->view->render('product', [
                'title' => $product['name'],
                'description' => (string) ($product['metadata']['description'] ?? ''),
            ])),
            'digital' => Response::html($this->view->render('buy', [
                'title' => $product['name'],
                'slug' => $slug,
                'amountCents' => (int) ($product['metadata']['amount_cents'] ?? 0),
                'currency' => strtoupper((string) ($product['metadata']['currency'] ?? 'usd')),
            ])),
            default => Response::html('<h1>Not found</h1>', 404),
        };
    }
}
