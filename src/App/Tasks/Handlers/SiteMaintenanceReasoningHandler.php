<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Business\PageViewRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Business\SiteRepository;
use LjHoliday\App\Business\WebsiteInspectionRepository;

/**
 * Site maintenance: the business's own public presence -- deliberately the smallest of the
 * five functional allocations, so routine site edits cannot crowd out the others. Acts only on
 * the permanent storefront and any other site already created; it does not decide what to sell
 * (product_development) or who to reach (customer_acquisition).
 */
final class SiteMaintenanceReasoningHandler extends FunctionalAreaReasoningHandler
{
    public function __construct(
        \LjHoliday\App\Agent\FunctionalAreaRepository $areas,
        \LjHoliday\App\Agent\ObjectiveRepository $objectives,
        \LjHoliday\App\Agent\AgentProposalRepository $proposals,
        \LjHoliday\App\Agent\AgentService $agent,
        \LjHoliday\App\Tasks\TaskQueue $queue,
        \LjHoliday\App\Business\ActivityLog $activity,
        \LjHoliday\App\Agent\FunctionalAreaBudget $budget,
        \LjHoliday\App\Agent\AgentReasoningGuard $guard,
        private readonly SiteRepository $sites,
        private readonly WebsiteInspectionRepository $inspections,
        private readonly PageViewRepository $pageViews,
        private readonly ProductRepository $products,
    ) {
        parent::__construct($areas, $objectives, $proposals, $agent, $queue, $activity, $budget, $guard);
    }

    public function areaKey(): string
    {
        return 'site_maintenance';
    }

    public function allowedActions(): array
    {
        return ['create_site', 'update_site_page', 'publish_site', 'retire_site', 'revert_site_page', 'inspect_website', 'note'];
    }

    protected function buildContext(array $activeObjectives): array
    {
        $unreviewedInspections = $this->inspections->recentUnreviewed(1);
        $viewTotals = $this->pageViews->totalsForAllSlugs('site');

        // Marked reviewed now, at the point its content actually enters a reasoning call's
        // context -- never shown a second time, so the same screenshot's image-token cost is
        // never paid twice regardless of how this call's own outcome settles.
        foreach ($unreviewedInspections as $inspection) {
            $this->inspections->markReviewed((int) $inspection['id']);
            if ($inspection['screenshot_data_uri'] !== null) {
                $this->imagesForNextCall[] = $inspection['screenshot_data_uri'];
            }
        }

        return [
            'active_objectives' => $activeObjectives,
            'published_sites' => array_map(
                static fn (array $s): array => [
                    'slug' => $s['slug'],
                    'name' => $s['name'],
                    'status' => $s['status'],
                    'theme_key' => $s['theme_key'],
                    'is_permanent' => (bool) $s['is_permanent'],
                    'acquisition' => $viewTotals[$s['slug']] ?? ['last_7_days' => 0, 'all_time' => 0],
                ],
                $this->sites->all(),
            ),
            'published_products' => array_map(
                static fn (array $p): array => ['slug' => $p['slug'], 'name' => $p['name'], 'status' => $p['status']],
                array_values(array_filter($this->products->all(), static fn (array $p): bool => $p['status'] === 'published')),
            ),
            'recent_inspections' => array_map(
                static fn (array $i): array => [
                    'url' => $i['url'],
                    'target' => $i['target'],
                    'scores' => $i['scores'],
                    'issues' => $i['issues'],
                    'has_screenshot' => $i['screenshot_data_uri'] !== null,
                ],
                $unreviewedInspections,
            ),
            'recent_proposals' => array_map(
                static fn (array $p): array => [
                    'action_type' => $p['action_type'],
                    'status' => $p['status'],
                    'rationale' => $p['rationale'],
                    'rejection_reason' => $p['rejection_reason'],
                    'action_payload' => $p['action_payload'] !== null
                        ? json_decode((string) $p['action_payload'], true)
                        : null,
                ],
                $this->proposals->recentForArea($this->areaKey(), 10),
            ),
        ];
    }

    protected function promptText(): string
    {
        return 'You are this business\'s site maintenance function, acting independently of '
            . 'market research, product development, customer acquisition and business '
            . 'strategy, which each reason on their own separate schedule. Take the single next '
            . 'bounded action that fixes a real, demonstrated deficiency in the public site -- '
            . 'never a cosmetic change made for its own sake, since this function\'s own time and '
            . 'budget are intentionally the smallest of the five. update_site_page changes a '
            . 'page\'s theme, copy or sections (including the permanent storefront\'s own pages '
            . '-- "index", "calculator", "product", "buy", "order" -- as a presentation skin '
            . 'over their existing, working logic); create_site starts a genuinely new public '
            . 'presence under its own directory only when published_sites shows nothing already '
            . 'serves that purpose. published_products\' own real acquisition figures showing '
            . 'zero views at all is a distribution and discoverability problem worth '
            . 'investigating here; a product_list section always renders the real, currently '
            . 'published products -- never name a specific one directly, and there is no section '
            . 'type for a testimonial or endorsement of any kind. Inspect your own public-facing '
            . 'work with inspect_website(target: self) as a prospective customer would -- recent '
            . 'inspection scores and issues are in recent_inspections, and when one has a '
            . 'screenshot it is attached to this very call as an actual image; look at it, not '
            . 'just the scores. publish_site is refused unless publication is separately enabled. '
            . 'If recent_proposals shows a rejected or failed attempt, address its specific '
            . 'rejection_reason before repeating a similar action. If nothing here shows a real '
            . 'deficiency, record a brief note saying so, rather than inventing busywork.';
    }
}
