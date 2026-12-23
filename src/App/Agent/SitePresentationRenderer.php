<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Business\ProductRepository;

/**
 * Turns an already-validated presentation spec into real markup -- deterministic PHP, never
 * the model's own text. Every piece of agent-supplied text is escaped here; a product_list
 * section renders ProductRepository's live, real published digital products, queried fresh at
 * render time, never a product named in the spec itself -- there is no way for a stored spec to
 * go stale or to feature something that was never actually published.
 */
final class SitePresentationRenderer
{
    public function __construct(private readonly ProductRepository $products)
    {
    }

    /** @param list<array<string, mixed>> $sections */
    public function renderSections(array $sections): string
    {
        $html = '';
        foreach ($sections as $section) {
            $html .= match ($section['type']) {
                'hero' => $this->renderHero($section),
                'text_block' => $this->renderTextBlock($section),
                'feature_grid' => $this->renderFeatureGrid($section),
                'product_list' => $this->renderProductList($section),
                'cta' => $this->renderCta($section),
                default => '',
            };
        }

        return $html;
    }

    private function renderHero(array $section): string
    {
        $subcopy = $section['subcopy'] !== '' ? '<p>' . $this->esc($section['subcopy']) . '</p>' : '';

        return '<section class="site-hero"><h1>' . $this->esc($section['headline']) . "</h1>{$subcopy}</section>";
    }

    private function renderTextBlock(array $section): string
    {
        $heading = $section['heading'] !== '' ? '<h2>' . $this->esc($section['heading']) . '</h2>' : '';

        return "<section class=\"site-section\">{$heading}<p>" . nl2br($this->esc($section['body']), false) . '</p></section>';
    }

    private function renderFeatureGrid(array $section): string
    {
        $heading = $section['heading'] !== '' ? '<h2>' . $this->esc($section['heading']) . '</h2>' : '';
        $items = '';
        foreach ($section['items'] as $item) {
            $body = $item['body'] !== '' ? '<p>' . $this->esc($item['body']) . '</p>' : '';
            $items .= '<div class="resource-card"><h3>' . $this->esc($item['title']) . "</h3>{$body}</div>";
        }

        return "<section class=\"site-section\">{$heading}{$items}</section>";
    }

    private function renderProductList(array $section): string
    {
        $heading = $section['heading'] !== '' ? '<h2>' . $this->esc($section['heading']) . '</h2>' : '';
        $note = $section['note'] !== '' ? '<p class="lede">' . $this->esc($section['note']) . '</p>' : '';

        $digitalProducts = array_values(array_filter(
            $this->products->all('published'),
            static fn (array $product): bool => $product['product_type'] === 'digital',
        ));

        if ($digitalProducts === []) {
            $cards = '<p class="empty-note">Nothing published yet. Check back soon.</p>';
        } else {
            $cards = '';
            foreach ($digitalProducts as $product) {
                $amountCents = (int) ($product['metadata']['amount_cents'] ?? 0);
                $currency = strtoupper((string) ($product['metadata']['currency'] ?? 'usd'));
                $price = number_format($amountCents / 100, 2) . ' ' . $currency;
                $slug = (string) $product['slug'];
                $cards .= '<div class="product-card"><h3>' . $this->esc((string) $product['name']) . '</h3><p>'
                    . $this->esc($price) . '</p><a class="button" href="/' . $this->esc($slug) . '">View product</a></div>';
            }
        }

        return "<section class=\"site-section\">{$heading}{$note}{$cards}</section>";
    }

    private function renderCta(array $section): string
    {
        return '<section class="site-section"><a class="button" href="' . $this->esc($section['href']) . '">'
            . $this->esc($section['text']) . '</a></section>';
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
