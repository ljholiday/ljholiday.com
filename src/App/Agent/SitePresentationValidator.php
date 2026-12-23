<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use DomainException;

/**
 * Validates a declarative presentation spec against SitePresentationSchema's closed grammar --
 * the same role FormulaValidator plays for a spreadsheet formula. A spec that fails here is
 * refused outright; nothing partially-valid is ever stored or rendered. The model only ever
 * produces this structured input; SitePresentationRenderer, deterministic PHP, is what actually
 * turns a validated spec into markup.
 */
final class SitePresentationValidator
{
    /**
     * For a full page on an agent-created site: theme, navigation and an ordered list of
     * sections. Returns the same spec, normalized (missing optional keys filled in), never a
     * partially-checked one.
     *
     * @param array<string, mixed> $spec
     * @return array{theme_key: string, nav: list<array{label: string, href: string}>, sections: list<array<string, mixed>>}
     */
    public function validatePageSpec(array $spec): array
    {
        $themeKey = $this->validateThemeKey((string) ($spec['theme_key'] ?? 'minimal'));
        $nav = $this->validateNav($spec['nav'] ?? []);

        $rawSections = $spec['sections'] ?? [];
        if (!is_array($rawSections) || $rawSections === []) {
            throw new DomainException('A page needs at least one section.');
        }
        if (count($rawSections) > SitePresentationSchema::MAX_SECTIONS_PER_PAGE) {
            throw new DomainException('A page cannot exceed ' . SitePresentationSchema::MAX_SECTIONS_PER_PAGE . ' sections.');
        }

        $sections = [];
        foreach ($rawSections as $section) {
            if (!is_array($section)) {
                throw new DomainException('Each section must be an object.');
            }
            $sections[] = $this->validateSection($section);
        }

        return ['theme_key' => $themeKey, 'nav' => $nav, 'sections' => $sections];
    }

    /**
     * For the permanent storefront site's pages: a presentation skin over an already-working
     * page, never full section content -- theme and optional copy overrides only.
     *
     * @param array<string, mixed> $spec
     * @return array{kind: 'presentation_skin', theme_key: string, headline: ?string, subcopy: ?string}
     */
    public function validateSkinSpec(array $spec): array
    {
        $themeKey = $this->validateThemeKey((string) ($spec['theme_key'] ?? 'minimal'));

        $headline = isset($spec['headline']) ? trim((string) $spec['headline']) : null;
        if ($headline === '') {
            $headline = null;
        }
        if ($headline !== null && mb_strlen($headline) > SitePresentationSchema::MAX_HEADLINE_CHARS) {
            throw new DomainException('headline cannot exceed ' . SitePresentationSchema::MAX_HEADLINE_CHARS . ' characters.');
        }

        $subcopy = isset($spec['subcopy']) ? trim((string) $spec['subcopy']) : null;
        if ($subcopy === '') {
            $subcopy = null;
        }
        if ($subcopy !== null && mb_strlen($subcopy) > SitePresentationSchema::MAX_SUBCOPY_CHARS) {
            throw new DomainException('subcopy cannot exceed ' . SitePresentationSchema::MAX_SUBCOPY_CHARS . ' characters.');
        }

        return ['kind' => 'presentation_skin', 'theme_key' => $themeKey, 'headline' => $headline, 'subcopy' => $subcopy];
    }

    public function validateThemeKey(string $themeKey): string
    {
        if (!in_array($themeKey, SitePresentationSchema::THEMES, true)) {
            throw new DomainException("Unknown theme_key: {$themeKey}");
        }

        return $themeKey;
    }

    /** @return list<array{label: string, href: string}> */
    public function validateNav(mixed $rawNav): array
    {
        if (!is_array($rawNav)) {
            throw new DomainException('nav must be a list.');
        }
        if (count($rawNav) > SitePresentationSchema::MAX_NAV_ITEMS) {
            throw new DomainException('nav cannot exceed ' . SitePresentationSchema::MAX_NAV_ITEMS . ' items.');
        }

        $nav = [];
        foreach ($rawNav as $item) {
            if (!is_array($item)) {
                throw new DomainException('Each nav item must be an object.');
            }
            $label = trim((string) ($item['label'] ?? ''));
            $href = trim((string) ($item['href'] ?? ''));
            if ($label === '' || mb_strlen($label) > SitePresentationSchema::MAX_LABEL_CHARS) {
                throw new DomainException('A nav item needs a non-empty label of at most ' . SitePresentationSchema::MAX_LABEL_CHARS . ' characters.');
            }
            if (!SitePresentationSchema::isSafeInternalHref($href)) {
                throw new DomainException("A nav item's href must be an internal path starting with '/': {$href}");
            }
            $nav[] = ['label' => $label, 'href' => $href];
        }

        return $nav;
    }

    /** @param array<string, mixed> $section */
    private function validateSection(array $section): array
    {
        $type = (string) ($section['type'] ?? '');
        if (!in_array($type, SitePresentationSchema::SECTION_TYPES, true)) {
            throw new DomainException("Unknown section type: {$type}");
        }

        return match ($type) {
            'hero' => $this->validateHero($section),
            'text_block' => $this->validateTextBlock($section),
            'feature_grid' => $this->validateFeatureGrid($section),
            'product_list' => $this->validateProductList($section),
            'cta' => $this->validateCta($section),
        };
    }

    private function validateHero(array $section): array
    {
        $headline = trim((string) ($section['headline'] ?? ''));
        if ($headline === '' || mb_strlen($headline) > SitePresentationSchema::MAX_HEADLINE_CHARS) {
            throw new DomainException('A hero section needs a non-empty headline of at most ' . SitePresentationSchema::MAX_HEADLINE_CHARS . ' characters.');
        }
        $subcopy = trim((string) ($section['subcopy'] ?? ''));
        if (mb_strlen($subcopy) > SitePresentationSchema::MAX_SUBCOPY_CHARS) {
            throw new DomainException('A hero section\'s subcopy cannot exceed ' . SitePresentationSchema::MAX_SUBCOPY_CHARS . ' characters.');
        }

        return ['type' => 'hero', 'headline' => $headline, 'subcopy' => $subcopy];
    }

    private function validateTextBlock(array $section): array
    {
        $heading = trim((string) ($section['heading'] ?? ''));
        if (mb_strlen($heading) > SitePresentationSchema::MAX_HEADLINE_CHARS) {
            throw new DomainException('A text_block heading cannot exceed ' . SitePresentationSchema::MAX_HEADLINE_CHARS . ' characters.');
        }
        $body = trim((string) ($section['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > SitePresentationSchema::MAX_BODY_CHARS) {
            throw new DomainException('A text_block needs a non-empty body of at most ' . SitePresentationSchema::MAX_BODY_CHARS . ' characters.');
        }

        return ['type' => 'text_block', 'heading' => $heading, 'body' => $body];
    }

    private function validateFeatureGrid(array $section): array
    {
        $heading = trim((string) ($section['heading'] ?? ''));
        if (mb_strlen($heading) > SitePresentationSchema::MAX_HEADLINE_CHARS) {
            throw new DomainException('A feature_grid heading cannot exceed ' . SitePresentationSchema::MAX_HEADLINE_CHARS . ' characters.');
        }

        $rawItems = $section['items'] ?? [];
        if (!is_array($rawItems) || $rawItems === []) {
            throw new DomainException('A feature_grid needs at least one item.');
        }
        if (count($rawItems) > SitePresentationSchema::MAX_FEATURE_ITEMS) {
            throw new DomainException('A feature_grid cannot exceed ' . SitePresentationSchema::MAX_FEATURE_ITEMS . ' items.');
        }

        $items = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                throw new DomainException('Each feature_grid item must be an object.');
            }
            $title = trim((string) ($item['title'] ?? ''));
            $body = trim((string) ($item['body'] ?? ''));
            if ($title === '' || mb_strlen($title) > SitePresentationSchema::MAX_FEATURE_TITLE_CHARS) {
                throw new DomainException('A feature_grid item needs a non-empty title of at most ' . SitePresentationSchema::MAX_FEATURE_TITLE_CHARS . ' characters.');
            }
            if (mb_strlen($body) > SitePresentationSchema::MAX_FEATURE_BODY_CHARS) {
                throw new DomainException('A feature_grid item\'s body cannot exceed ' . SitePresentationSchema::MAX_FEATURE_BODY_CHARS . ' characters.');
            }
            $items[] = ['title' => $title, 'body' => $body];
        }

        return ['type' => 'feature_grid', 'heading' => $heading, 'items' => $items];
    }

    /**
     * Always renders the business's real, currently published digital products, queried live
     * at render time -- the spec names no specific product, so this section can never go stale
     * or be used to feature something that was never actually published.
     */
    private function validateProductList(array $section): array
    {
        $heading = trim((string) ($section['heading'] ?? ''));
        if (mb_strlen($heading) > SitePresentationSchema::MAX_HEADLINE_CHARS) {
            throw new DomainException('A product_list heading cannot exceed ' . SitePresentationSchema::MAX_HEADLINE_CHARS . ' characters.');
        }
        $note = trim((string) ($section['note'] ?? ''));
        if (mb_strlen($note) > SitePresentationSchema::MAX_SUBCOPY_CHARS) {
            throw new DomainException('A product_list note cannot exceed ' . SitePresentationSchema::MAX_SUBCOPY_CHARS . ' characters.');
        }

        return ['type' => 'product_list', 'heading' => $heading, 'note' => $note];
    }

    private function validateCta(array $section): array
    {
        $text = trim((string) ($section['text'] ?? ''));
        $href = trim((string) ($section['href'] ?? ''));
        if ($text === '' || mb_strlen($text) > SitePresentationSchema::MAX_LABEL_CHARS) {
            throw new DomainException('A cta needs a non-empty text of at most ' . SitePresentationSchema::MAX_LABEL_CHARS . ' characters.');
        }
        if (!SitePresentationSchema::isSafeInternalHref($href)) {
            throw new DomainException("A cta's href must be an internal path starting with '/': {$href}");
        }

        return ['type' => 'cta', 'text' => $text, 'href' => $href];
    }
}
