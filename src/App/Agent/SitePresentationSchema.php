<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

/**
 * The closed, enumerable vocabulary a site page's declarative spec can ever use -- the same
 * "fixed grammar, not an open one" discipline ArtifactGeneratorRegistry and
 * AgentActionExecutor::ACTION_TYPES already hold formats and actions to. Nothing here is a
 * business decision, a product name or a strategy: it is pure structure (which kinds of
 * section exist, how big one can be) that every site's content is built from.
 *
 * Testimonials are deliberately not a section type in this vocabulary: this codebase's
 * standing principle against fabricated testimonials is enforced structurally here, by never
 * offering the capability at all, rather than left to prompt language alone.
 */
final class SitePresentationSchema
{
    /** CSS variable presets in public/assets/themes.css -- a closed set, never arbitrary CSS. */
    public const THEMES = ['editorial', 'modern', 'bold', 'minimal', 'classic'];

    /** Full page-section kinds, for an agent-created site's own pages. */
    public const SECTION_TYPES = ['hero', 'text_block', 'feature_grid', 'product_list', 'cta'];

    public const MAX_SITES = 5;
    public const MAX_PAGES_PER_SITE = 8;
    public const MAX_SECTIONS_PER_PAGE = 12;
    public const MAX_NAV_ITEMS = 6;
    public const MAX_FEATURE_ITEMS = 6;

    public const MAX_HEADLINE_CHARS = 120;
    public const MAX_SUBCOPY_CHARS = 600;
    public const MAX_BODY_CHARS = 1200;
    public const MAX_LABEL_CHARS = 60;
    public const MAX_FEATURE_TITLE_CHARS = 80;
    public const MAX_FEATURE_BODY_CHARS = 300;

    /** An internal relative path only -- no scheme, no host, never an open redirect or an external link disguised as one. */
    public static function isSafeInternalHref(string $href): bool
    {
        return strlen($href) <= 200 && preg_match('#^/[A-Za-z0-9\-/]*$#D', $href) === 1;
    }
}
