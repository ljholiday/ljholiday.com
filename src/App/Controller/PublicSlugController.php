<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Business\ProductRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;

/**
 * The single-segment catch-all's real dispatcher: a product and an agent-created site share
 * one slug namespace (enforced at creation in ProductRepository/SiteRepository), so a request
 * for /{slug} tries a published product first, then falls back to a published site's own
 * index page -- SiteController::show() 404s on its own when neither matches.
 */
final class PublicSlugController
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly ProductController $productController,
        private readonly SiteController $siteController,
    ) {
    }

    public function show(Request $request, string $slug): Response
    {
        $product = $this->products->find($slug);
        if ($product !== null && $product['status'] === 'published') {
            return $this->productController->show($request, $slug);
        }

        return $this->siteController->show($request, $slug);
    }
}
