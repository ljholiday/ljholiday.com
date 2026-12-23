<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Agent\PresentationSkinLookup;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\FulfillmentService;
use LjHoliday\App\Commerce\OrderRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;
use RuntimeException;
use Throwable;

/** The buyer's own order status page and the protected digital download it unlocks once paid. */
final class OrderController
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ProductRepository $products,
        private readonly FulfillmentService $fulfillment,
        private readonly View $view,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
        private readonly PresentationSkinLookup $skins,
    ) {
    }

    public function show(Request $request, string $accessKey): Response
    {
        $order = $this->orders->findByAccessKey($accessKey);
        if ($order === null) {
            return Response::html('<h1>Not found</h1>', 404);
        }

        $sessionId = $request->query('session_id');
        if (is_string($sessionId) && $order['paid_at'] === null && $order['session_id'] === $sessionId) {
            try {
                // Best-effort immediate confirmation after the Stripe redirect; the webhook
                // and the recurring reconcile task will still confirm it if this fails.
                $this->fulfillment->fulfillFromSession($sessionId);
                $order = $this->orders->findByAccessKey($accessKey);
            } catch (Throwable) {
                // Ignored: status below simply stays "pending" until a later check succeeds.
            }
        }

        $product = $this->products->findById((int) $order['product_id']);
        $status = $order['reversal_reason'] !== null ? $order['reversal_reason'] : ($order['paid_at'] !== null ? 'paid' : 'pending');
        $skin = $this->skins->forWebsitePage('order');

        return Response::html($this->view->render('order', [
            'title' => 'Your order',
            'productName' => $product['name'] ?? 'Unknown product',
            'status' => $status,
            'accessKey' => $accessKey,
            'themeKey' => $skin['theme_key'] ?? 'minimal',
            'headline' => $skin['headline'] ?? null,
            'subcopy' => $skin['subcopy'] ?? null,
        ]));
    }

    public function download(Request $request, string $accessKey): Response
    {
        $order = $this->orders->findByAccessKey($accessKey);
        if ($order === null || $order['paid_at'] === null || $order['reversal_reason'] !== null) {
            return Response::html('<h1>Not found</h1>', 404);
        }

        $product = $this->products->findById((int) $order['product_id']);
        $downloadPath = (string) ($product['metadata']['download_path'] ?? '');

        try {
            $absolute = $this->resolveWithinStorage($downloadPath);
        } catch (RuntimeException) {
            return Response::html('<h1>Not found</h1>', 404);
        }

        $this->orders->recordDownload((int) $order['id']);

        $contents = (string) file_get_contents($absolute);

        // Legacy metadata (a product created before artifact_format existed) has no recorded
        // format at all -- it is, and always was, a markdown.text deliverable, the only format
        // that ever existed before this registry did.
        $formatKey = (string) ($product['metadata']['artifact_format'] ?? 'markdown.text');
        $generatorSpec = $this->artifactGenerators->find($formatKey);
        $contentType = $generatorSpec?->contentType ?? 'application/octet-stream';

        return new Response($contents, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . basename($absolute) . '"',
            'Content-Length' => (string) strlen($contents),
        ]);
    }

    /** Only a path inside storage/products/ may ever be served; anything else is a configuration bug. */
    private function resolveWithinStorage(string $relativePath): string
    {
        $root = realpath(dirname(__DIR__, 3) . '/storage/products');
        $target = $root !== false ? realpath($root . '/' . ltrim($relativePath, '/')) : false;

        if ($root === false || $target === false || !str_starts_with($target, $root . DIRECTORY_SEPARATOR) || !is_file($target)) {
            throw new RuntimeException("Download artifact is missing or outside storage/products: {$relativePath}");
        }

        return $target;
    }
}
