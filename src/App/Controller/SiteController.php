<?php

declare(strict_types=1);

namespace LjHoliday\App\Controller;

use LjHoliday\App\Agent\SitePresentationRenderer;
use LjHoliday\App\Business\PageViewRepository;
use LjHoliday\App\Business\SitePageRepository;
use LjHoliday\App\Business\SiteRepository;
use LjHoliday\Framework\Http\Request;
use LjHoliday\Framework\Http\Response;
use LjHoliday\Framework\View\View;

/**
 * Serves an agent-created site under its own directory (/{slug} for its index page,
 * /{slug}/{page} for any other) -- never the permanent storefront, which keeps its own
 * dedicated WebsiteController, routes and templates. Content is always a stored, already
 * validated spec rendered by SitePresentationRenderer, never markup this controller itself
 * constructs from agent-supplied text.
 */
final class SiteController
{
    public function __construct(
        private readonly SiteRepository $sites,
        private readonly SitePageRepository $pages,
        private readonly SitePresentationRenderer $renderer,
        private readonly PageViewRepository $pageViews,
        private readonly View $view,
    ) {
    }

    public function show(Request $request, string $slug): Response
    {
        return $this->renderPage($slug, 'index');
    }

    public function showPage(Request $request, string $site, string $page): Response
    {
        return $this->renderPage($site, $page);
    }

    private function renderPage(string $siteSlug, string $pageSlug): Response
    {
        $site = $this->sites->find($siteSlug);
        if ($site === null || $site['status'] !== 'published' || (bool) $site['is_permanent']) {
            return Response::html('<h1>Not found</h1>', 404);
        }

        $page = $this->pages->findPage((int) $site['id'], $pageSlug);
        $current = $page !== null ? $this->pages->currentVersion((int) $page['id']) : null;
        if ($current === null) {
            return Response::html('<h1>Not found</h1>', 404);
        }

        $spec = $current['spec'];
        $this->pageViews->record('site', $siteSlug);

        return Response::html($this->view->render('sites/page', [
            'title' => (string) $site['name'],
            'siteName' => (string) $site['name'],
            'siteSlug' => $siteSlug,
            'themeKey' => (string) $spec['theme_key'],
            'nav' => $spec['nav'],
            'sectionsHtml' => $this->renderer->renderSections($spec['sections']),
        ]));
    }
}
