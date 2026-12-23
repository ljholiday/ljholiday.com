<?php

declare(strict_types=1);

namespace LjHoliday\App\Agent;

use LjHoliday\App\Business\SitePageRepository;
use LjHoliday\App\Business\SiteRepository;

/**
 * The read side of the permanent storefront site's presentation skin: looked up by every
 * public controller that renders one of its pages (WebsiteController, ProductController,
 * OrderController), never creating the site row itself -- only update_site_page does that, so
 * an ordinary page view never writes to the database. Returns null, never a default theme,
 * when nothing has been set yet; each template supplies its own current, already-working
 * fallback in that case.
 */
final class PresentationSkinLookup
{
    public function __construct(
        private readonly SiteRepository $sites,
        private readonly SitePageRepository $pages,
    ) {
    }

    /** @return array{theme_key: string, headline: ?string, subcopy: ?string}|null */
    public function forWebsitePage(string $pageSlug): ?array
    {
        $site = $this->sites->find(SiteRepository::PERMANENT_SLUG);
        if ($site === null) {
            return null;
        }

        $page = $this->pages->findPage((int) $site['id'], $pageSlug);
        if ($page === null) {
            return null;
        }

        $current = $this->pages->currentVersion((int) $page['id']);

        return $current['spec'] ?? null;
    }
}
