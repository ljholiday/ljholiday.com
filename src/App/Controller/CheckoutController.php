<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use DomainException;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\CheckoutService;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use RuntimeException;

/** Starts a Stripe Checkout Session for one published digital product. */
final class CheckoutController
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly CheckoutService $checkout,
    ) {
    }

    public function start(Request $request, string $slug): Response
    {
        $product = $this->products->find($slug);
        if ($product === null) {
            return Response::html('<h1>Not found</h1>', 404);
        }

        $ljref = (string) $request->query('ljref', '');

        try {
            $url = $this->checkout->create($product, $request->remoteAddress(), $ljref);
        } catch (DomainException $error) {
            return Response::html(htmlspecialchars($error->getMessage()), 429);
        } catch (RuntimeException $error) {
            return Response::html(htmlspecialchars($error->getMessage()), 503);
        }

        return Response::redirect($url, 303);
    }
}
