<?php

declare(strict_types=1);

namespace LjHoliday\App\Commerce;

/**
 * Provisions a digital product's real Stripe Product and Price in test mode, with
 * deterministic duplicate prevention: a Price's lookup_key is unique among active prices, so
 * re-pricing the same product slug always finds and reuses or supersedes its own prior price
 * rather than ever creating an unbounded number of them.
 */
final class StripeProductService
{
    public function __construct(private readonly StripeGateway $stripe)
    {
    }

    /** @return array{product_id: string, price_id: string} */
    public function ensureProductAndPrice(string $slug, string $name, int $amountCents, string $currency): array
    {
        $client = $this->stripe->client();
        $lookupKey = $this->lookupKeyFor($slug);

        $existingPrices = $client->prices->all(['lookup_keys' => [$lookupKey], 'active' => true, 'limit' => 1]);
        $existing = $existingPrices->data[0] ?? null;

        if (is_object($existing) && (int) $existing->unit_amount === $amountCents && strtolower((string) $existing->currency) === strtolower($currency)) {
            // The exact price already on file for this slug: reuse it rather than creating a duplicate.
            return ['product_id' => (string) $existing->product, 'price_id' => (string) $existing->id];
        }

        $productId = is_object($existing) ? (string) $existing->product : $this->ensureProduct($slug, $name);

        if (is_object($existing)) {
            // Stripe Prices are immutable once created; a changed amount means a new Price
            // under the same lookup_key, which requires deactivating the old one first --
            // lookup_key is only unique among active prices.
            $client->prices->update($existing->id, ['active' => false]);
        }

        $price = $client->prices->create([
            'product' => $productId,
            'unit_amount' => $amountCents,
            'currency' => strtolower($currency),
            'lookup_key' => $lookupKey,
            'metadata' => ['ljholiday_slug' => $slug],
        ]);

        return ['product_id' => $productId, 'price_id' => (string) $price->id];
    }

    private function ensureProduct(string $slug, string $name): string
    {
        $client = $this->stripe->client();

        $found = $client->products->search([
            'query' => sprintf("metadata['ljholiday_slug']:'%s' AND active:'true'", $slug),
            'limit' => 1,
        ]);
        if (isset($found->data[0])) {
            return (string) $found->data[0]->id;
        }

        $product = $client->products->create([
            'name' => $name,
            'metadata' => ['ljholiday_slug' => $slug],
        ]);

        return (string) $product->id;
    }

    private function lookupKeyFor(string $slug): string
    {
        return 'ljholiday-' . $slug;
    }
}
