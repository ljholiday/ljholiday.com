<?php

declare(strict_types=1);

namespace LjHoliday\App\Tasks\Handlers;

use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorRegistry;
use LjHoliday\App\Agent\Artifacts\ArtifactGeneratorSpec;
use LjHoliday\App\Agent\OpportunityRepository;
use LjHoliday\App\Business\LedgerRepository;
use LjHoliday\App\Business\PageViewRepository;
use LjHoliday\App\Business\ProductPresentationRepository;
use LjHoliday\App\Business\ProductRepository;
use LjHoliday\App\Commerce\OrderRepository;

/**
 * Product development: turning an already-approved opportunity into a real, priced,
 * well-presented product, and revising an existing one's price or presentation against its
 * own real traffic and conversion data -- never deciding whether demand exists in the first
 * place (market_research's own function) or how it is found (customer_acquisition's own).
 */
final class ProductDevelopmentReasoningHandler extends FunctionalAreaReasoningHandler
{
    public function __construct(
        \LjHoliday\App\Agent\FunctionalAreaRepository $areas,
        \LjHoliday\App\Agent\ObjectiveRepository $objectives,
        \LjHoliday\App\Agent\AgentProposalRepository $proposals,
        \LjHoliday\App\Agent\AgentService $agent,
        \LjHoliday\App\Business\ActivityLog $activity,
        \LjHoliday\App\Agent\AgentReasoningGuard $guard,
        private readonly OpportunityRepository $opportunities,
        private readonly ProductRepository $products,
        private readonly ProductPresentationRepository $productPresentations,
        private readonly OrderRepository $orders,
        private readonly PageViewRepository $pageViews,
        private readonly LedgerRepository $ledger,
        private readonly ArtifactGeneratorRegistry $artifactGenerators,
    ) {
        parent::__construct($areas, $objectives, $proposals, $agent, $activity, $guard);
    }

    public function areaKey(): string
    {
        return 'product_development';
    }

    /**
     * True for every real state this area still has work to do in: an approved opportunity
     * with no product yet, an existing digital product with a deliverable but no price, a
     * draft product that is already priced and ready to publish, or a published product that
     * has sold and is ready to retire. The same has_deliverable/has_price shape buildContext()
     * itself sends the model, so this never drifts from what a real reasoning cycle would
     * actually find there to act on.
     */
    public function hasBacklog(): bool
    {
        if ($this->opportunities->existsApprovedWithoutProduct()) {
            return true;
        }

        $soldSlugs = [];
        foreach ($this->ledger->totalsByProduct() as $row) {
            if ($row['slug'] !== null && (int) $row['revenue_cents'] > 0) {
                $soldSlugs[$row['slug']] = true;
            }
        }

        foreach ($this->products->all() as $product) {
            $hasDeliverable = isset($product['metadata']['download_path']);
            $hasPrice = isset($product['metadata']['stripe_price_id']) || $product['product_type'] !== 'digital';

            if ($product['status'] === 'draft' && (($hasDeliverable && !$hasPrice) || $hasPrice)) {
                return true;
            }
            if ($product['status'] === 'published' && ($soldSlugs[$product['slug']] ?? false)) {
                return true;
            }
        }

        return false;
    }

    public function allowedActions(): array
    {
        return [
            'create_product', 'update_product_price', 'publish_product', 'retire_product',
            'update_product_presentation', 'revert_product_presentation', 'note',
        ];
    }

    protected function buildContext(array $activeObjectives): array
    {
        $paidCounts = $this->orders->paidCountsByProduct();
        $viewTotals = $this->pageViews->totalsForAllSlugs('product');

        return [
            'active_objectives' => $activeObjectives,
            'approved_opportunities_without_a_product' => array_values(array_filter(
                array_map(
                    static fn (array $o): array => [
                        'id' => (int) $o['id'],
                        'objective_id' => $o['objective_id'] !== null ? (int) $o['objective_id'] : null,
                        'description' => $o['description'],
                        'product_id' => $o['product_id'] !== null ? (int) $o['product_id'] : null,
                    ],
                    $this->opportunities->all('approved'),
                ),
                static fn (array $o): bool => $o['product_id'] === null,
            )),
            'products' => array_map(
                function (array $p) use ($paidCounts, $viewTotals): array {
                    $presentation = $this->productPresentations->currentVersion((int) $p['id']);
                    $views = $viewTotals[$p['slug']] ?? ['last_7_days' => 0, 'all_time' => 0];
                    $paid = $paidCounts[$p['slug']] ?? 0;

                    return [
                        'slug' => $p['slug'],
                        'name' => $p['name'],
                        'status' => $p['status'],
                        'product_type' => $p['product_type'],
                        'amount_cents' => $p['metadata']['amount_cents'] ?? null,
                        'currency' => $p['metadata']['currency'] ?? null,
                        'has_deliverable' => isset($p['metadata']['download_path']),
                        'has_price' => isset($p['metadata']['stripe_price_id']) || $p['product_type'] !== 'digital',
                        'presentation' => $presentation !== null ? [
                            'version' => (int) $presentation['version_number'],
                            'headline' => $presentation['spec']['headline'],
                            'description' => $presentation['spec']['description'],
                            'highlights' => $presentation['spec']['highlights'],
                        ] : null,
                        'acquisition' => [
                            'views_last_7_days' => $views['last_7_days'],
                            'views_all_time' => $views['all_time'],
                            'paid_orders_all_time' => $paid,
                            'conversion_rate' => $views['all_time'] > 0 ? round($paid / $views['all_time'], 4) : null,
                        ],
                    ];
                },
                $this->products->all(),
            ),
            'financial_performance' => [
                'overall' => $this->ledger->totals(),
                'by_product' => $this->ledger->totalsByProduct(),
            ],
            'manufacturing_capabilities' => array_map(
                static fn (ArtifactGeneratorSpec $g): array => [
                    'format_key' => $g->key,
                    'description' => $g->description,
                    'limitations' => $g->limitations,
                    'spec_instructions' => $g->generator->promptInstructions(),
                ],
                $this->artifactGenerators->all(),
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
        return 'You are this business\'s product development function, acting independently of '
            . 'market research, customer acquisition, site maintenance and business strategy, '
            . 'which each reason on their own separate schedule. Take the single next bounded '
            . 'action that builds, prices or improves a real product. An approved opportunity '
            . 'with no product_id yet is ready for create_product, naming a '
            . 'manufacturing_capabilities format_key its deliverable actually needs and a spec '
            . 'built exactly to that format\'s own spec_instructions -- a format not listed there '
            . 'has no real generator behind it. Price a draft product once it has a deliverable; '
            . 'publish_product is refused unless publication is separately enabled. A product '
            . 'whose presentation is null, or whose headline/description/highlights are generic '
            . 'rather than specific to what it actually is and who it serves, is not finished '
            . 'work regardless of whether it technically functions -- use '
            . 'update_product_presentation to write or revise that specific product\'s own sales '
            . 'copy (revert_product_presentation to restore an earlier version); this is distinct '
            . 'from update_product_price, which only sets what a customer pays. Use '
            . 'financial_performance and each product\'s own acquisition.views_last_7_days, '
            . 'views_all_time, paid_orders_all_time and conversion_rate (null, not zero, when '
            . 'there have been no views at all) to judge whether an already-published product is '
            . 'working: zero views is a distribution problem for customer_acquisition and site '
            . 'maintenance to address, not something you fix by editing presentation; views with '
            . 'a near-zero conversion_rate is a presentation, credibility or pricing problem you '
            . 'can actually act on here. Retire a poorly performing product only once you have '
            . 'actually investigated why it underperformed. If recent_proposals shows a rejected '
            . 'or failed attempt, address its specific rejection_reason before repeating a '
            . 'similar action. If nothing here is currently actionable, record a brief note '
            . 'explaining what you are waiting on, rather than inventing busywork.';
    }
}
